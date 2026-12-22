<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Drid\ScoringEngine;
use App\Domain\Drid\ScreeningInput;
use App\Domain\Drid\ScreeningResult;
use App\Models\Alert;
use App\Models\OgttTest;
use App\Models\Screening;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class ScreeningService
{
    public function __construct(
        private readonly RuleRepository $rules,
        private readonly ChangeCheckinService $checkins,
    ) {}

    /**
     * Evaluates a screening via the authoritative DRID engine and persists encrypted answers + result.
     *
     * @param array<string, mixed> $validatedAnswers
     */
    public function create(
        User $user,
        array $validatedAnswers,
        ?string $clientUuid = null,
        ?CarbonImmutable $evaluatedAt = null,
        string $source = 'server',
        bool $provisionalMismatch = false,
    ): Screening {
        $ruleSet = $this->rules->currentRuleSet();
        $today = $evaluatedAt ?? CarbonImmutable::now();

        // Check for completed OGTT to feed ADA diabetes (>=200 -> min High) or impaired (140-199 -> min Moderate) override
        $ogttOverall = $validatedAnswers['ogtt_overall'] ?? null;
        if ($ogttOverall === null) {
            $hasDiabetesOgtt = OgttTest::query()
                ->where('user_id', $user->id)
                ->where('status', 'completed')
                ->where('overall_category', 'diabetes')
                ->exists();
            if ($hasDiabetesOgtt) {
                $ogttOverall = 'diabetes';
            } else {
                $hasImpairedOgtt = OgttTest::query()
                    ->where('user_id', $user->id)
                    ->where('status', 'completed')
                    ->where('overall_category', 'prediabetes')
                    ->exists();
                if ($hasImpairedOgtt) {
                    $ogttOverall = 'prediabetes';
                }
            }
        }

        $chips = array_values(array_filter(
            (array) ($validatedAnswers['context_chips'] ?? []),
            static fn ($c): bool => is_string($c) && $c !== '',
        ));

        $enginePayload = $validatedAnswers;
        $enginePayload['ogtt_overall'] = $ogttOverall;

        // Spec Section 5: entry-time context chips mark glucose reading uncertain (never suppresses extreme alerts)
        if (in_array('not_fasted', $chips, true)) {
            $enginePayload['fasted_8h'] = false;
        }
        if (in_array('ill_today', $chips, true) || in_array('stressed', $chips, true)) {
            $enginePayload['reading_context_issue'] = true;
        }

        // Profile analytics fields (state, lga) and context chips are NEVER scored by ScoringEngine
        unset($enginePayload['state'], $enginePayload['lga'], $enginePayload['context_chips']);

        $engine = new ScoringEngine($ruleSet);
        $result = $engine->evaluate(ScreeningInput::fromArray($enginePayload), $today, $source);

        $tierWord = $result->tier !== null ? $ruleSet->tierName($result->tier) : null;

        $screening = Screening::query()->create([
            'reference_id' => $this->generateReferenceId('DR'),
            'user_id' => $user->id,
            'client_uuid' => $clientUuid,
            'state' => $user->state,
            'lga' => $user->lga,
            'age_band' => self::ageBand(isset($validatedAnswers['age_years']) ? (int) $validatedAnswers['age_years'] : null),
            'sex' => $validatedAnswers['sex'] ?? null,
            'answers' => $validatedAnswers,
            'result' => $this->serializeEngineResult($result),
            'kind' => $result->kind,
            'tier' => $tierWord,
            'confidence' => $result->confidence,
            'engine_version' => $result->engineVersion,
            'source' => $source,
            'provisional_mismatch' => $provisionalMismatch,
        ]);

        if ($result->kind === 'alert' && $result->alertType !== null) {
            Alert::query()->create([
                'reference_id' => $screening->reference_id,
                'source_type' => 'screening',
                'source_id' => $screening->id,
                'type' => $result->alertType,
                'status' => 'open',
            ]);
        }

        $this->checkins->saveReadingChips($user, 'screening', $screening->id, $chips);
        $this->checkins->evaluateAfterScreening($user, $screening, $chips);

        return $screening;
    }

    /** @return array<string, mixed> */
    public function serializeEngineResult(ScreeningResult $r): array
    {
        return [
            'kind' => $r->kind,
            'alert_type' => $r->alertType,
            'reason' => $r->referralReason,
            'score' => $r->score,
            'tier_index' => $r->tier,
            'confidence' => $r->confidence,
            'reasons' => $r->reasons,
            'next_step_key' => $r->nextStepKey,
            'engine_version' => $r->engineVersion,
            'source' => $r->source,
        ];
    }

    public static function ageBand(?int $age): ?string
    {
        if ($age === null) {
            return null;
        }

        return match (true) {
            $age < 35 => 'Under 35',
            $age <= 44 => '35 to 44',
            $age <= 64 => '45 to 64',
            default => '65 and over',
        };
    }

    private function generateReferenceId(string $prefix): string
    {
        do {
            $ref = $prefix . '-' . strtoupper(Str::random(8));
        } while (Screening::query()->where('reference_id', $ref)->exists());

        return $ref;
    }
}
