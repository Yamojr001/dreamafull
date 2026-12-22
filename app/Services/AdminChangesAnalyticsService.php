<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Changes\ChangeRules;
use App\Models\ChangeEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Aggregated, de-identified Admin Changes analytics service (Spec Section 7).
 * Enforces role boundaries (support blocked; analyst aggregates only; clinician/super_admin
 * get de-identified rows without free text) and small-cell suppression (< 10 distinct users).
 */
final class AdminChangesAnalyticsService
{
    public function __construct(private readonly RuleRepository $rules) {}

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function overview(User $staff, array $filters): array
    {
        $rules = ChangeRules::fromRulesArray($this->rules->currentRaw());
        $minCell = $rules->smallCellMin;
        $events = $this->filteredQuery($filters)->with('response')->get();

        $triggered = $events->count();
        $answered = $events->where('status', 'answered')->count();
        $skipped = $events->where('status', 'skipped')->count();
        $snoozed = $events->where('status', 'snoozed')->count();
        $dismissed = $events->where('status', 'dismissed')->count();
        $turnedOffUsers = User::query()->where('checkins_enabled', false)->count();

        $answeredEvents = $events->where('status', 'answered');
        $responseSeconds = $answeredEvents
            ->map(fn (ChangeEvent $e) => $e->response?->response_seconds)
            ->filter(fn ($v) => is_int($v) && $v > 0)
            ->sort()
            ->values();
        $medianSeconds = $responseSeconds->isEmpty()
            ? null
            : $responseSeconds->get((int) floor($responseSeconds->count() / 2));

        $measurementIssues = $answeredEvents->filter(fn (ChangeEvent $e) => (bool) ($e->response?->measurement_issue_reported ?? false))->count();
        $retested = $answeredEvents->where('retested_within_30d', true)->count();

        // Triggers by signal (all 6 signals split rise/up/gain vs fall/down/loss)
        $signalNames = ['fasting_glucose', 'hba1c', 'weight', 'bmi_category', 'systolic_bp', 'risk_tier'];
        $signalBuckets = [];
        foreach ($signalNames as $name) {
            $signalBuckets[$name] = ['signal' => $name, 'rises' => 0, 'falls' => 0, 'total' => 0, 'users' => []];
        }
        foreach ($events as $ev) {
            foreach ((array) $ev->signals as $sig) {
                $name = (string) ($sig['name'] ?? '');
                if (!isset($signalBuckets[$name])) {
                    continue;
                }
                $dir = (string) ($sig['direction'] ?? '');
                if (in_array($dir, ['rise', 'gain', 'up'], true)) {
                    $signalBuckets[$name]['rises']++;
                } else {
                    $signalBuckets[$name]['falls']++;
                }
                $signalBuckets[$name]['total']++;
                $signalBuckets[$name]['users'][$ev->user_id] = true;
            }
        }
        $triggersBySignal = array_values(array_map(function (array $b) use ($minCell): array {
            $distinctUsers = count($b['users']);
            $suppressed = $distinctUsers > 0 && $distinctUsers < $minCell;

            return [
                'signal' => $b['signal'],
                'rises' => $suppressed ? null : $b['rises'],
                'falls' => $suppressed ? null : $b['falls'],
                'total' => $suppressed ? null : $b['total'],
                'suppressed' => $suppressed,
                'display' => $suppressed ? 'Fewer than 10' : (string) $b['total'],
            ];
        }, $signalBuckets));

        // Seasonality: check-ins per month with Ramadan & Harmattan markers
        $monthlyMap = [];
        foreach ($events as $ev) {
            $m = $ev->created_at?->format('Y-m') ?? now()->format('Y-m');
            if (!isset($monthlyMap[$m])) {
                $monthlyMap[$m] = ['month' => $m, 'count' => 0, 'users' => []];
            }
            $monthlyMap[$m]['count']++;
            $monthlyMap[$m]['users'][$ev->user_id] = true;
        }
        ksort($monthlyMap);
        $seasonality = array_values(array_map(function (array $m) use ($minCell): array {
            $distinct = count($m['users']);
            $suppressed = $distinct > 0 && $distinct < $minCell;
            $monthNum = (int) substr($m['month'], 5, 2);
            $marker = match (true) {
                in_array($monthNum, [11, 12, 1, 2], true) => 'Harmattan',
                in_array($monthNum, [2, 3], true) => 'Ramadan',
                default => null,
            };

            return [
                'month' => $m['month'],
                'count' => $suppressed ? null : $m['count'],
                'suppressed' => $suppressed,
                'display' => $suppressed ? 'Fewer than 10' : (string) $m['count'],
                'marker' => $marker,
            ];
        }, $monthlyMap));

        // Geography: table of states with small-cell rule applied
        $stateMap = [];
        foreach ($events as $ev) {
            $st = $ev->state ?: 'Unspecified';
            if (!isset($stateMap[$st])) {
                $stateMap[$st] = ['state' => $st, 'triggered' => 0, 'answered' => 0, 'users' => [], 'factors' => []];
            }
            $stateMap[$st]['triggered']++;
            $stateMap[$st]['users'][$ev->user_id] = true;
            if ($ev->status === 'answered') {
                $stateMap[$st]['answered']++;
                foreach ((array) ($ev->response?->factor_keys ?? []) as $fk) {
                    $stateMap[$st]['factors'][$fk] = ($stateMap[$st]['factors'][$fk] ?? 0) + 1;
                }
            }
        }
        $byState = [];
        foreach ($stateMap as $row) {
            $distinct = count($row['users']);
            $suppressed = $distinct < $minCell;
            arsort($row['factors']);
            $topFactor = array_key_first($row['factors']);
            $byState[] = [
                'state' => $row['state'],
                'triggered' => $suppressed ? null : $row['triggered'],
                'response_rate' => $suppressed ? null : ($row['triggered'] > 0 ? round(($row['answered'] / $row['triggered']) * 100, 1) : 0.0),
                'top_factor' => $suppressed ? null : $topFactor,
                'suppressed' => $suppressed,
                'display' => $suppressed ? 'Fewer than 10' : (string) $row['triggered'],
            ];
        }
        usort($byState, static fn (array $a, array $b): int => ($b['triggered'] ?? -1) <=> ($a['triggered'] ?? -1));

        // Outcomes: re-tests within 30 days & tier deltas
        $outcomes = [
            'retested_within_30d' => $retested,
            'tier_improved' => $answeredEvents->filter(fn (ChangeEvent $e) => $e->retest_tier_delta !== null && $e->retest_tier_delta < 0)->count(),
            'tier_same' => $answeredEvents->filter(fn (ChangeEvent $e) => $e->retest_tier_delta === 0)->count(),
            'tier_worsened' => $answeredEvents->filter(fn (ChangeEvent $e) => $e->retest_tier_delta !== null && $e->retest_tier_delta > 0)->count(),
        ];

        $payload = [
            'small_cell_min' => $minCell,
            'tiles' => [
                'triggered' => $triggered,
                'answered' => $answered,
                'skipped' => $skipped,
                'snoozed' => $snoozed,
                'dismissed' => $dismissed,
                'turned_off_users' => $turnedOffUsers,
                'response_rate' => $triggered > 0 ? round(($answered / $triggered) * 100, 1) : 0.0,
                'median_response_seconds' => $medianSeconds,
                'measurement_issue_rate' => $answered > 0 ? round(($measurementIssues / $answered) * 100, 1) : 0.0,
                'retest_30d_rate' => $answered > 0 ? round(($retested / $answered) * 100, 1) : 0.0,
            ],
            'triggers_by_signal' => $triggersBySignal,
            'seasonality' => $seasonality,
            'by_state' => $byState,
            'outcomes' => $outcomes,
        ];

        // Clinician reviewer & super_admin receive de-identified event rows (reference_id, age_band, state, signal, structured factor_keys — NEVER free text).
        // Analyst receives strictly aggregated data ONLY (zero reference_ids, zero free text).
        if ($staff->hasAnyRole(['clinician', 'super_admin', 'admin'])) {
            $payload['deidentified_events'] = $events->take(50)->map(fn (ChangeEvent $e) => [
                'reference_id' => $e->reference_id,
                'age_band' => $e->age_band,
                'state' => $e->state,
                'signals' => $e->signals,
                'label' => $e->label,
                'status' => $e->status,
                'categories' => $e->response?->factor_keys ?? [],
                'created_at' => $e->created_at?->toIso8601String(),
            ])->values()->all();
        }

        return $payload;
    }

    /**
     * Share of answered check-ins mentioning each factor split by glucose rises/falls & weight gain/loss.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function factors(array $filters): array
    {
        $minCell = ChangeRules::fromRulesArray($this->rules->currentRaw())->smallCellMin;
        $events = $this->filteredQuery($filters)->where('status', 'answered')->with('response')->get();

        $groups = [
            'glucose_rises' => ['signal' => 'fasting_glucose', 'direction' => 'rise'],
            'glucose_falls' => ['signal' => 'fasting_glucose', 'direction' => 'fall'],
            'weight_gain' => ['signal' => 'weight', 'direction' => 'gain'],
            'weight_loss' => ['signal' => 'weight', 'direction' => 'loss'],
        ];

        $out = [];
        foreach ($groups as $key => $spec) {
            $matching = $events->filter(function (ChangeEvent $e) use ($spec): bool {
                foreach ((array) $e->signals as $sig) {
                    if (($sig['name'] ?? '') === $spec['signal'] && ($sig['direction'] ?? '') === $spec['direction']) {
                        return true;
                    }
                }

                return false;
            });

            $total = $matching->count();
            $distinctUsers = $matching->pluck('user_id')->unique()->count();
            if ($distinctUsers > 0 && $distinctUsers < $minCell) {
                $out[$key] = ['total' => null, 'suppressed' => true, 'display' => 'Fewer than 10', 'factors' => []];
                continue;
            }

            $counts = [];
            foreach ($matching as $ev) {
                foreach ((array) ($ev->response?->factor_keys ?? []) as $fk) {
                    $counts[$fk] = ($counts[$fk] ?? 0) + 1;
                }
            }
            arsort($counts);
            $rows = [];
            foreach ($counts as $fk => $c) {
                $rows[] = [
                    'factor' => $fk,
                    'count' => $c < $minCell ? null : $c,
                    'percent' => ($c < $minCell || $total === 0) ? null : round(($c / $total) * 100, 1),
                    'suppressed' => $c < $minCell,
                    'display' => $c < $minCell ? 'Fewer than 10' : round(($c / max(1, $total)) * 100, 1) . '%',
                ];
            }
            $out[$key] = ['total' => $total, 'suppressed' => false, 'factors' => $rows];
        }

        return ['small_cell_min' => $minCell, 'groups' => $out];
    }

    /**
     * Measurement quality & medication change category counts (Spec Section 7).
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function quality(array $filters): array
    {
        $minCell = ChangeRules::fromRulesArray($this->rules->currentRaw())->smallCellMin;
        $events = $this->filteredQuery($filters)->where('status', 'answered')->with('response')->get();
        $answered = $events->count();

        $measKeys = ['new_device', 'different_lab_or_clinic', 'not_fasted', 'different_time_of_day', 'unsure_if_measured_correctly'];
        $medKeys = ['started_new', 'stopped', 'changed_dose', 'missed_doses', 'steroids', 'herbal_or_traditional'];

        $measCounts = array_fill_keys($measKeys, 0);
        $medCounts = array_fill_keys($medKeys, 0);
        $anyMeas = 0;

        foreach ($events as $ev) {
            $fks = (array) ($ev->response?->factor_keys ?? []);
            if ($ev->response?->measurement_issue_reported) {
                $anyMeas++;
            }
            foreach ($measKeys as $k) {
                if (in_array($k, $fks, true)) {
                    $measCounts[$k]++;
                }
            }
            foreach ($medKeys as $k) {
                if (in_array($k, $fks, true)) {
                    $medCounts[$k]++;
                }
            }
        }

        $formatCounts = static fn (array $map): array => array_values(array_map(
            static fn (string $k, int $c): array => [
                'key' => $k,
                'count' => ($c > 0 && $c < $minCell) ? null : $c,
                'suppressed' => $c > 0 && $c < $minCell,
                'display' => ($c > 0 && $c < $minCell) ? 'Fewer than 10' : (string) $c,
            ],
            array_keys($map),
            array_values($map),
        ));

        return [
            'small_cell_min' => $minCell,
            'answered_total' => $answered,
            'measurement_issue_share_percent' => $answered > 0 ? round(($anyMeas / $answered) * 100, 1) : 0.0,
            'measurement_categories' => $formatCounts($measCounts),
            'medication_categories' => $formatCounts($medCounts),
        ];
    }

    /**
     * Read-only trigger threshold performance (Spec Section 7).
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function tuning(array $filters): array
    {
        $rawRules = $this->rules->currentRaw();
        $rules = ChangeRules::fromRulesArray($rawRules);
        $events = $this->filteredQuery($filters)->with('response')->get();

        $defs = [
            'fasting_glucose' => $rawRules['change_triggers']['glucose'] ?? ['min_abs_mgdl' => 30, 'min_rel_percent' => 20, 'window_days' => 30],
            'hba1c' => $rawRules['change_triggers']['hba1c'] ?? ['min_points' => 0.5, 'min_gap_days' => 56, 'max_gap_days' => 180],
            'weight' => $rawRules['change_triggers']['weight'] ?? ['percent' => 5, 'kg' => 3],
            'bmi_category' => $rawRules['change_triggers']['bmi_category'] ?? ['min_weight_percent' => 2, 'window_days' => 90],
            'systolic_bp' => $rawRules['change_triggers']['systolic'] ?? ['min_mmhg' => 20, 'window_days' => 30],
            'risk_tier' => $rawRules['change_triggers']['tier'] ?? ['min_levels' => 1, 'window_days' => 90],
        ];

        $rows = [];
        foreach ($defs as $signal => $threshold) {
            $matching = $events->filter(function (ChangeEvent $e) use ($signal): bool {
                foreach ((array) $e->signals as $sig) {
                    if (($sig['name'] ?? '') === $signal) {
                        return true;
                    }
                }

                return false;
            });
            $fires = $matching->count();
            $answered = $matching->where('status', 'answered');
            $ansCount = $answered->count();
            $meas = $answered->filter(fn (ChangeEvent $e) => (bool) ($e->response?->measurement_issue_reported ?? false))->count();
            $retest = $answered->where('retested_within_30d', true)->count();

            $rows[] = [
                'signal' => $signal,
                'threshold' => $threshold,
                'fires' => ($fires > 0 && $fires < $rules->smallCellMin) ? null : $fires,
                'suppressed' => $fires > 0 && $fires < $rules->smallCellMin,
                'display_fires' => ($fires > 0 && $fires < $rules->smallCellMin) ? 'Fewer than 10' : (string) $fires,
                'measurement_issue_rate' => $ansCount > 0 ? round(($meas / $ansCount) * 100, 1) : 0.0,
                'retest_30d_rate' => $ansCount > 0 ? round(($retest / $ansCount) * 100, 1) : 0.0,
            ];
        }

        return [
            'rules_version' => (string) ($rawRules['version'] ?? 'drid-2.0.0'),
            'small_cell_min' => $rules->smallCellMin,
            'read_only' => true,
            'signals' => $rows,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return Builder<ChangeEvent>
     */
    private function filteredQuery(array $filters): Builder
    {
        $query = ChangeEvent::query();

        $days = (int) ($filters['days'] ?? 90);
        if ($days > 0) {
            $query->where('created_at', '>=', now()->subDays($days));
        }
        if (!empty($filters['state']) && is_string($filters['state'])) {
            $query->where('state', $filters['state']);
        }
        if (!empty($filters['age_band']) && is_string($filters['age_band'])) {
            $query->where('age_band', $filters['age_band']);
        }
        if (!empty($filters['signal']) && is_string($filters['signal'])) {
            $sig = $filters['signal'];
            $query->where('signals', 'like', '%"name":"' . $sig . '"%');
        }

        return $query;
    }
}
