<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Changes\ChangeDetector;
use App\Domain\Changes\ChangeRules;
use App\Domain\Changes\PatternAnalyzer;
use App\Domain\Changes\SuppressionEvaluator;
use App\Domain\Drid\GlucoseUnit;
use App\Models\ChangeEvent;
use App\Models\ChangeResponse;
use App\Models\GlucoseLog;
use App\Models\LifeEvent;
use App\Models\ReadingContext;
use App\Models\Screening;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class ChangeCheckinService
{
    public function __construct(
        private readonly RuleRepository $rules,
        private readonly ChangeDetector $detector,
        private readonly SuppressionEvaluator $suppression,
        private readonly PatternAnalyzer $patterns,
    ) {}

    public function currentRules(): ChangeRules
    {
        return ChangeRules::fromRulesArray($this->rules->currentRaw());
    }

    /**
     * Records context chips for any reading (glucose_log, screening, weight, bp).
     *
     * @param list<string> $chips
     */
    public function saveReadingChips(User $user, string $readingType, int $readingId, array $chips): void
    {
        $clean = array_values(array_unique(array_filter($chips, static fn ($c) => is_string($c) && $c !== '')));
        if ($clean === []) {
            return;
        }

        ReadingContext::query()->create([
            'user_id' => $user->id,
            'reading_id' => $readingId,
            'reading_type' => $readingType,
            'chips' => $clean,
        ]);
    }

    /**
     * Evaluates change signals after a new monitoring glucose reading is stored.
     * Never suppresses extreme glucose alerts and never alters saved risk scores.
     *
     * @param list<string> $chips
     */
    public function evaluateAfterGlucoseLog(User $user, GlucoseLog $current, array $chips = []): ?ChangeEvent
    {
        $rules = $this->currentRules();
        $this->markRecentCheckinsRetested($user, $current->logged_at ? CarbonImmutable::instance($current->logged_at) : CarbonImmutable::now(), null);

        $alertActive = in_array($current->flagged, ['low', 'very_high'], true);
        if ($current->context !== 'fasting') {
            return null;
        }

        $previous = GlucoseLog::query()
            ->where('user_id', $user->id)
            ->where('id', '!=', $current->id)
            ->where('context', 'fasting')
            ->where('logged_at', '<=', $current->logged_at)
            ->orderByDesc('logged_at')
            ->first();

        if ($previous === null) {
            return null;
        }

        $comparison = [
            'fasting_glucose' => [
                'previous' => [
                    'value' => (float) $previous->value_mgdl,
                    'unit' => 'mgdl',
                    'date' => $previous->logged_at->toDateString(),
                    'context' => $previous->context,
                    'source' => $previous->reading_source ?? 'meter',
                ],
                'current' => [
                    'value' => (float) $current->value_mgdl,
                    'unit' => 'mgdl',
                    'date' => $current->logged_at->toDateString(),
                    'context' => $current->context,
                    'source' => $current->reading_source ?? 'meter',
                ],
            ],
        ];

        return $this->maybeCreateEvent($user, $comparison, $chips, $alertActive, $rules);
    }

    /**
     * Evaluates all comparable change signals after a new screening is saved.
     * Never alters the saved screening score, tier, or alerts.
     *
     * @param list<string> $chips
     */
    public function evaluateAfterScreening(User $user, Screening $current, array $chips = []): ?ChangeEvent
    {
        $rules = $this->currentRules();
        $alertActive = $current->kind === 'alert';
        $currentDate = $current->created_at ? CarbonImmutable::instance($current->created_at) : CarbonImmutable::now();

        $previous = Screening::query()
            ->where('user_id', $user->id)
            ->where('id', '!=', $current->id)
            ->where('kind', 'result')
            ->latest('created_at')
            ->first();

        $currTierIdx = $current->result['tier_index'] ?? null;
        $prevTierIdx = $previous?->result['tier_index'] ?? null;
        $tierDelta = ($currTierIdx !== null && $prevTierIdx !== null) ? ((int) $currTierIdx - (int) $prevTierIdx) : null;
        $this->markRecentCheckinsRetested($user, $currentDate, $tierDelta);

        if ($previous === null) {
            return null;
        }

        $prevAns = (array) $previous->answers;
        $currAns = (array) $current->answers;
        $prevDate = $previous->created_at ? $previous->created_at->toDateString() : $currentDate->toDateString();
        $currDateStr = $currentDate->toDateString();

        $comparison = [];

        // 1. Fasting glucose
        if (isset($prevAns['glucose_value'], $currAns['glucose_value'])) {
            $comparison['fasting_glucose'] = [
                'previous' => [
                    'value' => (float) $prevAns['glucose_value'],
                    'unit' => (string) ($prevAns['glucose_unit'] ?? 'mgdl'),
                    'date' => (string) ($prevAns['lab_date'] ?? $prevDate),
                    'context' => (($prevAns['fasted_8h'] ?? true) === true) ? 'fasting' : 'random',
                    'source' => $prevAns['reading_source'] ?? null,
                ],
                'current' => [
                    'value' => (float) $currAns['glucose_value'],
                    'unit' => (string) ($currAns['glucose_unit'] ?? 'mgdl'),
                    'date' => (string) ($currAns['lab_date'] ?? $currDateStr),
                    'context' => (($currAns['fasted_8h'] ?? true) === true) ? 'fasting' : 'random',
                    'source' => $currAns['reading_source'] ?? null,
                ],
            ];
        }

        // 2. HbA1c
        if (isset($prevAns['hba1c_percent'], $currAns['hba1c_percent'])) {
            $comparison['hba1c'] = [
                'previous' => ['value' => (float) $prevAns['hba1c_percent'], 'date' => (string) ($prevAns['lab_date'] ?? $prevDate)],
                'current' => ['value' => (float) $currAns['hba1c_percent'], 'date' => (string) ($currAns['lab_date'] ?? $currDateStr)],
            ];
        }

        // 3. Weight & BMI category
        if (isset($prevAns['weight_kg'], $currAns['weight_kg'])) {
            $comparison['weight'] = [
                'previous' => ['value' => (float) $prevAns['weight_kg'], 'date' => $prevDate],
                'current' => ['value' => (float) $currAns['weight_kg'], 'date' => $currDateStr],
            ];
            if (isset($prevAns['height_cm'], $currAns['height_cm']) && (float) $prevAns['height_cm'] > 0 && (float) $currAns['height_cm'] > 0) {
                $prevBmi = (float) $prevAns['weight_kg'] / ((((float) $prevAns['height_cm']) / 100) ** 2);
                $currBmi = (float) $currAns['weight_kg'] / ((((float) $currAns['height_cm']) / 100) ** 2);
                $comparison['bmi'] = [
                    'previous' => ['bmi' => round($prevBmi, 1), 'weight_kg' => (float) $prevAns['weight_kg'], 'date' => $prevDate],
                    'current' => ['bmi' => round($currBmi, 1), 'weight_kg' => (float) $currAns['weight_kg'], 'date' => $currDateStr],
                ];
            }
        }

        // 4. Systolic BP
        if (isset($prevAns['systolic'], $currAns['systolic'])) {
            $comparison['systolic'] = [
                'previous' => ['value' => (int) $prevAns['systolic'], 'date' => $prevDate],
                'current' => ['value' => (int) $currAns['systolic'], 'date' => $currDateStr],
            ];
        }

        // 5. Risk tier
        if ($currTierIdx !== null && $prevTierIdx !== null) {
            $comparison['risk_tier'] = [
                'previous' => ['tier_index' => (int) $prevTierIdx, 'tier_name' => (string) ($previous->tier ?? ''), 'date' => $prevDate],
                'current' => ['tier_index' => (int) $currTierIdx, 'tier_name' => (string) ($current->tier ?? ''), 'date' => $currDateStr],
            ];
        }

        return $this->maybeCreateEvent($user, $comparison, $chips, $alertActive, $rules);
    }

    /** @return array<string, mixed>|null */
    public function pendingFor(User $user): ?array
    {
        if (!$user->checkins_enabled || $user->context_survey_consented_at === null) {
            return null;
        }
        if ($user->checkin_snoozed_until !== null && $user->checkin_snoozed_until->isFuture()) {
            return null;
        }

        $event = ChangeEvent::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['pending', 'snoozed'])
            ->where(function ($q): void {
                $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now());
            })
            ->where(function ($q): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->latest('created_at')
            ->first();

        if ($event === null) {
            return null;
        }

        $rules = $this->currentRules();

        return $this->serializeChangeEvent($event) + [
            'ask_keep_checkins_on' => (int) $user->consecutive_checkin_skips >= $rules->skipsBeforeAskingToTurnOff,
        ];
    }

    /**
     * Persists voluntary survey answers, updates descriptive label only, and returns closing message key.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function respond(User $user, ChangeEvent $event, array $payload): array
    {
        $answers = $this->sanitizeAnswers($user, (array) ($payload['answers'] ?? []));
        $note = isset($payload['note']) && is_string($payload['note']) ? mb_substr(trim($payload['note']), 0, 200) : null;
        if ($note === '') {
            $note = null;
        }

        $signals = (array) $event->signals;
        $label = $this->detector->classifyLabel($signals, $answers);
        $closingKey = $this->detector->closingMessageKey($signals, $answers, $label);

        $measurementIssues = array_values(array_diff((array) ($answers['measurement'] ?? []), ['nothing_changed', 'not_sure']));
        $medicationChanges = array_values(array_diff((array) ($answers['medication'] ?? []), ['none', 'not_sure']));
        $factorKeys = $this->extractFactorKeys($answers);

        $response = ChangeResponse::query()->updateOrCreate(
            ['change_event_id' => $event->id],
            [
                'answers' => $answers,
                'note' => $note,
                'closing_message_key' => $closingKey,
                'measurement_issue_reported' => $measurementIssues !== [],
                'medication_change_reported' => $medicationChanges !== [],
                'factor_keys' => $factorKeys,
                'response_seconds' => isset($payload['response_seconds']) ? max(1, (int) $payload['response_seconds']) : null,
                'answered_at' => now(),
            ],
        );

        $event->update([
            'label' => $label,
            'status' => 'answered',
            'snoozed_until' => null,
        ]);

        $user->update([
            'consecutive_checkin_skips' => 0,
            'checkin_snoozed_until' => null,
        ]);

        return [
            'event' => $this->serializeChangeEvent($event->fresh(['response']) ?? $event),
            'closing_message_key' => $response->closing_message_key,
            'has_active_doctor_share' => $user->shares()->whereNull('revoked_at')->where('expires_at', '>', now())->exists(),
        ];
    }

    /** @return array<string, mixed> */
    public function snooze(User $user, ChangeEvent $event): array
    {
        $rules = $this->currentRules();
        // "Not now" snoozes for 3 days, once.
        if ((int) $event->snooze_count >= 1) {
            return $this->dismiss($user, $event, false);
        }

        $until = now()->addDays($rules->snoozeDays);
        $event->update([
            'status' => 'snoozed',
            'snooze_count' => (int) $event->snooze_count + 1,
            'snoozed_until' => $until,
        ]);
        $user->update(['checkin_snoozed_until' => $until]);

        return [
            'status' => 'snoozed',
            'snoozed_until' => $until->toIso8601String(),
            'ask_keep_checkins_on' => false,
        ];
    }

    /** @return array<string, mixed> */
    public function dismiss(User $user, ChangeEvent $event, bool $turnOff): array
    {
        $rules = $this->currentRules();

        if ($turnOff) {
            $event->update(['status' => 'dismissed', 'snoozed_until' => null]);
            $user->update([
                'checkins_enabled' => false,
                'checkin_snoozed_until' => null,
            ]);

            return [
                'status' => 'dismissed',
                'checkins_enabled' => false,
                'ask_keep_checkins_on' => false,
            ];
        }

        $skips = (int) $user->consecutive_checkin_skips + 1;
        $event->update(['status' => 'skipped', 'snoozed_until' => null]);
        $user->update([
            'consecutive_checkin_skips' => $skips,
            'checkin_snoozed_until' => null,
        ]);

        return [
            'status' => 'skipped',
            'checkins_enabled' => (bool) $user->checkins_enabled,
            'consecutive_skips' => $skips,
            'ask_keep_checkins_on' => $skips >= $rules->skipsBeforeAskingToTurnOff,
        ];
    }

    /**
     * Builds the full patient "My changes" payload (Spec Section 6).
     *
     * @return array<string, mixed>
     */
    public function insightsFor(User $user): array
    {
        $rules = $this->currentRules();

        // Build glucose, weight, and BP timeline points
        $glucoseSeries = $user->glucoseLogs()
            ->orderBy('logged_at')
            ->get()
            ->map(fn (GlucoseLog $g) => [
                'date' => $g->logged_at->toDateString(),
                'value' => (float) $g->value_mgdl,
                'context' => $g->context,
                'source' => $g->reading_source ?? 'meter',
                'chips' => $g->context_chips ?? [],
            ])->values()->all();

        $weightSeries = [];
        $bpSeries = [];
        foreach ($user->screenings()->orderBy('created_at')->get() as $s) {
            $ans = (array) $s->answers;
            $d = $s->created_at?->toDateString() ?? now()->toDateString();
            if (isset($ans['glucose_value'])) {
                $mg = GlucoseUnit::toMgdl((float) $ans['glucose_value'], (string) ($ans['glucose_unit'] ?? 'mgdl'));
                $glucoseSeries[] = [
                    'date' => (string) ($ans['lab_date'] ?? $d),
                    'value' => (float) $mg,
                    'context' => (($ans['fasted_8h'] ?? true) === true) ? 'fasting' : 'random',
                    'source' => (string) ($ans['reading_source'] ?? 'laboratory'),
                    'chips' => [],
                ];
            }
            if (isset($ans['weight_kg'])) {
                $weightSeries[] = ['date' => $d, 'value' => (float) $ans['weight_kg']];
            }
            if (isset($ans['systolic'])) {
                $bpSeries[] = [
                    'date' => $d,
                    'systolic' => (int) $ans['systolic'],
                    'diastolic' => isset($ans['diastolic']) ? (int) $ans['diastolic'] : null,
                ];
            }
        }
        usort($glucoseSeries, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        // Life events + answered change check-in markers
        $lifeEvents = $user->lifeEvents()->orderByDesc('started_on')->get()->map(fn (LifeEvent $le) => [
            'id' => $le->id,
            'category' => $le->category,
            'key' => $le->key,
            'started_on' => $le->started_on->toDateString(),
            'note' => $le->note,
        ])->values()->all();

        $changeEvents = $user->changeEvents()->with('response')->orderByDesc('created_at')->get();
        $cards = $changeEvents->map(fn (ChangeEvent $e) => $this->serializeChangeEvent($e))->values()->all();

        $markers = [];
        foreach ($lifeEvents as $le) {
            $markers[] = [
                'date' => $le['started_on'],
                'type' => 'life_event',
                'key' => $le['key'],
                'category' => $le['category'],
                'note' => $le['note'],
            ];
        }
        foreach ($changeEvents as $e) {
            if ($e->status === 'answered' && $e->response !== null) {
                $primary = $e->signals[0] ?? null;
                $factors = (array) ($e->response->factor_keys ?? []);
                if ($primary !== null && $factors !== []) {
                    $markers[] = [
                        'date' => (string) ($primary['to_date'] ?? $e->created_at?->toDateString()),
                        'type' => 'checkin',
                        'key' => (string) $factors[0],
                        'factors' => array_slice($factors, 0, 3),
                        'change_event_id' => $e->id,
                    ];
                }
            }
        }
        usort($markers, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        // Pattern analyzer (strictly >= 3 total events and >= 2 with factor)
        $patternInput = [];
        foreach ($changeEvents as $e) {
            if ($e->status !== 'answered' || $e->response === null) {
                continue;
            }
            $factors = (array) ($e->response->factor_keys ?? []);
            foreach ((array) $e->signals as $sig) {
                $patternInput[] = [
                    'signal' => (string) ($sig['name'] ?? ''),
                    'direction' => (string) ($sig['direction'] ?? ''),
                    'factors' => $factors,
                ];
            }
        }
        $patterns = $this->patterns->analyze($patternInput, $rules);

        // Good news list (improved check-ins)
        $goodNews = $changeEvents
            ->filter(fn (ChangeEvent $e) => $e->label === 'improved')
            ->take(3)
            ->map(fn (ChangeEvent $e) => [
                'id' => $e->id,
                'signals' => $e->signals,
                'factors' => array_slice((array) ($e->response?->factor_keys ?? []), 0, 3),
                'date' => $e->created_at?->toDateString(),
            ])->values()->all();

        $latestAnswered = $changeEvents->first(fn (ChangeEvent $e) => $e->status === 'answered' && $e->response !== null);

        return [
            'timeline' => [
                'glucose' => $glucoseSeries,
                'weight' => $weightSeries,
                'bp' => $bpSeries,
                'markers' => $markers,
            ],
            'change_cards' => $cards,
            'life_events' => $lifeEvents,
            'patterns' => $patterns,
            'pattern_disclaimer' => 'This shows what was happening at the same time. It does not prove a cause.',
            'good_news' => $goodNews,
            'next_step_key' => $latestAnswered?->response?->closing_message_key ?? 'default_added_to_history',
            'checkins_enabled' => (bool) $user->checkins_enabled,
            'context_survey_consented' => $user->context_survey_consented_at !== null,
        ];
    }

    /**
     * Generates the patient's own downloadable "My report" PDF summary (Spec Section 6).
     */
    public function buildPatientReportPdf(User $user): string
    {
        $insights = $this->insightsFor($user);
        $latestScreening = $user->screenings()->latest()->first();
        $pdf = new SimplePdfBuilder(
            title: 'Dreama — My Health & Changes Summary',
            subtitle: 'Generated ' . now()->format('d M Y, H:i') . ' UTC  |  Personal copy',
            watermark: 'Dreama Personal Report  |  ' . now()->toDateString(),
            footer: 'Patient-reported screening data. Not a diagnosis.',
        );

        $pdf->addHeading('Latest Risk Screening');
        if ($latestScreening !== null) {
            $pdf->addLine(sprintf(
                'Reference: %s | Tier: %s | Score: %s | Confidence: %s | Date: %s',
                $latestScreening->reference_id,
                $latestScreening->tier ?? $latestScreening->kind,
                $latestScreening->result['score'] ?? '-',
                $latestScreening->confidence ?? '-',
                $latestScreening->created_at?->toDateString() ?? '-',
            ));
        } else {
            $pdf->addLine('No risk screening recorded yet.');
        }

        $pdf->addSpacer()->addHeading('Recorded Changes & Check-ins');
        if ($insights['change_cards'] === []) {
            $pdf->addLine('No change check-ins recorded yet.');
        } else {
            foreach (array_slice($insights['change_cards'], 0, 12) as $card) {
                $sig = $card['signals'][0] ?? null;
                $sigText = $sig !== null
                    ? sprintf('%s: %s -> %s (%s to %s)', $sig['name'], $sig['from_value'], $sig['to_value'], $sig['from_date'] ?? '-', $sig['to_date'] ?? '-')
                    : 'Change event';
                $factors = implode(', ', (array) ($card['reported_factors'] ?? []));
                $pdf->addLine(sprintf('[%s] %s | Factors: %s', strtoupper((string) $card['label']), $sigText, $factors !== '' ? $factors : 'None reported'));
            }
        }

        $pdf->addSpacer()->addHeading('Logged Life Events');
        if ($insights['life_events'] === []) {
            $pdf->addLine('No self-started life events logged yet.');
        } else {
            foreach (array_slice($insights['life_events'], 0, 12) as $le) {
                $pdf->addLine(sprintf('%s — %s (%s)', $le['started_on'], $le['key'], $le['category']));
            }
        }

        $pdf->addSpacer()->addHeading('Patterns Observed');
        if ($insights['patterns'] === []) {
            $pdf->addLine('Not enough answered check-ins yet to summarize recurring patterns (minimum 3 similar changes required).');
        } else {
            foreach ($insights['patterns'] as $p) {
                $pdf->addLine(sprintf(
                    'In %d of your %d %s %ss, you also noted %s.',
                    $p['count_with_factor'],
                    $p['total_events'],
                    str_replace('_', ' ', (string) $p['signal']),
                    $p['direction'],
                    str_replace('_', ' ', (string) $p['factor']),
                ));
            }
            $pdf->addLine('Note: This shows what was happening at the same time. It does not prove a cause.');
        }

        return $pdf->render();
    }

    /** @return array<string, mixed> */
    public function serializeChangeEvent(ChangeEvent $event): array
    {
        $resp = $event->relationLoaded('response') ? $event->response : $event->response()->first();

        return [
            'id' => $event->id,
            'reference_id' => $event->reference_id,
            'signals' => $event->signals,
            'label' => $event->label,
            'status' => $event->status,
            'snooze_count' => (int) $event->snooze_count,
            'snoozed_until' => $event->snoozed_until?->toIso8601String(),
            'created_at' => $event->created_at?->toIso8601String(),
            'answered_at' => $resp?->answered_at?->toIso8601String(),
            'reported_factors' => $resp?->factor_keys ?? [],
            'closing_message_key' => $resp?->closing_message_key,
            'answers' => $resp?->answers,
            'note' => $resp?->note,
        ];
    }

    /**
     * @param array<string, mixed> $comparison
     * @param list<string> $chips
     */
    private function maybeCreateEvent(
        User $user,
        array $comparison,
        array $chips,
        bool $alertActive,
        ChangeRules $rules,
    ): ?ChangeEvent {
        $detected = $this->detector->detect($comparison, $rules);
        if (!$detected['triggered']) {
            return null;
        }

        $lastClosed = ChangeEvent::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['answered', 'skipped', 'dismissed'])
            ->latest('updated_at')
            ->first();

        $daysSinceLast = $lastClosed?->updated_at !== null
            ? (int) $lastClosed->updated_at->diffInDays(now())
            : null;

        $promptsIn90 = ChangeEvent::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subDays(90))
            ->count();

        $eval = $this->suppression->evaluate([
            'alert_active' => $alertActive,
            'reading_chips' => $chips,
            'checkins_enabled' => (bool) $user->checkins_enabled,
            'has_consent' => $user->context_survey_consented_at !== null,
            'snoozed_until_in_future' => $user->checkin_snoozed_until !== null && $user->checkin_snoozed_until->isFuture(),
            'days_since_last_prompt' => $daysSinceLast,
            'prompts_in_90_days' => $promptsIn90,
            'consecutive_skips' => (int) $user->consecutive_checkin_skips,
        ], $rules);

        if (!$eval['allow']) {
            return null;
        }

        // Collapse into any still-pending event created today so user never gets double prompts
        $existingPending = ChangeEvent::query()
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->latest('created_at')
            ->first();

        if ($existingPending !== null) {
            return $existingPending;
        }

        $latestScreening = $user->screenings()->latest()->first();

        return ChangeEvent::query()->create([
            'reference_id' => 'CH-' . strtoupper(Str::random(8)),
            'user_id' => $user->id,
            'state' => $user->state,
            'age_band' => $latestScreening?->age_band,
            'signals' => $detected['signals'],
            'label' => $detected['label'],
            'status' => 'pending',
            'expires_at' => now()->addDays(14),
        ]);
    }

    private function markRecentCheckinsRetested(User $user, CarbonImmutable $now, ?int $tierDelta): void
    {
        ChangeEvent::query()
            ->where('user_id', $user->id)
            ->where('status', 'answered')
            ->where('retested_within_30d', false)
            ->where('created_at', '>=', $now->subDays(30))
            ->where('created_at', '<', $now)
            ->update([
                'retested_within_30d' => true,
                'retest_tier_delta' => $tierDelta,
            ]);
    }

    /**
     * Enforces mutual exclusion for none/not_sure/nothing_changed and strips female-only options for male users.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function sanitizeAnswers(User $user, array $raw): array
    {
        $multiFields = ['measurement', 'medication', 'food_drink', 'activity', 'health_stress', 'environment', 'habits'];
        $clean = $raw;

        foreach ($multiFields as $field) {
            if (!isset($clean[$field]) || !is_array($clean[$field])) {
                continue;
            }
            $vals = array_values(array_unique(array_filter($clean[$field], static fn ($v) => is_string($v) && $v !== '')));
            if ($field === 'health_stress' && $user->gender === 'male') {
                $vals = array_values(array_diff($vals, ['new_pregnancy']));
            }
            if (in_array('not_sure', $vals, true)) {
                $vals = ['not_sure'];
            } elseif (in_array('none', $vals, true)) {
                $vals = ['none'];
            } elseif (in_array('nothing_changed', $vals, true)) {
                $vals = ['nothing_changed'];
            }
            $clean[$field] = $vals;
        }

        return $clean;
    }

    /**
     * Extracts structured enum factor keys (never free text) for pattern analysis and admin aggregates.
     *
     * @param array<string, mixed> $answers
     * @return list<string>
     */
    private function extractFactorKeys(array $answers): array
    {
        $keys = [];
        foreach (['measurement', 'medication', 'food_drink', 'activity', 'health_stress', 'environment', 'habits'] as $field) {
            foreach ((array) ($answers[$field] ?? []) as $val) {
                if (is_string($val) && !in_array($val, ['none', 'not_sure', 'nothing_changed', ''], true)) {
                    $keys[] = $val;
                }
            }
        }
        if (isset($answers['feeling']) && in_array($answers['feeling'], ['better', 'worse'], true)) {
            $keys[] = 'feeling_' . $answers['feeling'];
        }

        return array_values(array_unique($keys));
    }
}
