<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Drid\GlucoseUnit;
use App\Jobs\SendOgttReminderJob;
use App\Models\Alert;
use App\Models\OgttTest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OgttService
{
    public function __construct(private readonly RuleRepository $rules) {}

    /** @param array{pregnant: bool, diagnosed: bool, unwell_today: bool, prep_confirmed: bool} $input */
    public function start(User $user, array $input): OgttTest
    {
        if ($input['pregnant'] || $input['diagnosed'] || $input['unwell_today']) {
            throw ValidationException::withMessages([
                'eligibility' => ['OGTT cannot be started right now. Speak with a nurse or doctor first.'],
            ]);
        }

        if (!$input['prep_confirmed']) {
            throw ValidationException::withMessages([
                'prep_confirmed' => ['Confirm all preparation steps (8 to 14 hours fasting, 75 g glucose drink ready, and 2 hours rest) before starting.'],
            ]);
        }

        $ruleSet = $this->rules->currentRuleSet();

        return OgttTest::query()->create([
            'reference_id' => 'OG-' . strtoupper(Str::random(8)),
            'user_id' => $user->id,
            'state' => $user->state,
            'status' => 'eligible',
            'eligibility' => $input,
            'engine_version' => $ruleSet->version,
        ]);
    }

    /** @param array{baseline_value: float, baseline_unit: string, baseline_source: string, baseline_time: string} $input */
    public function recordBaseline(OgttTest $test, array $input): OgttTest
    {
        if (!in_array($test->status, ['eligible', 'baseline_logged'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Baseline reading can only be recorded before starting the glucose drink.'],
            ]);
        }

        $ruleSet = $this->rules->currentRuleSet();
        $mgdl = GlucoseUnit::toMgdl($input['baseline_value'], (string) $input['baseline_unit']);
        $stopAlert = $ruleSet->ogttInterpreter->baselineStopAlertType($mgdl);

        $baseline = [
            'original_value' => (float) $input['baseline_value'],
            'original_unit' => (string) $input['baseline_unit'],
            'value_mgdl' => $mgdl,
            'source' => (string) $input['baseline_source'],
            'time' => (string) $input['baseline_time'],
            'category' => $ruleSet->ogttInterpreter->fasting($mgdl)->wireValue(),
        ];

        $test->update([
            'baseline' => $baseline,
            'meter_sourced' => $test->meter_sourced || $input['baseline_source'] === 'meter',
            'status' => $stopAlert !== null ? 'stopped' : 'baseline_logged',
            'stop_alert_type' => $stopAlert,
        ]);

        if ($stopAlert !== null) {
            Alert::query()->create([
                'reference_id' => $test->reference_id,
                'source_type' => 'ogtt',
                'source_id' => $test->id,
                'type' => $stopAlert,
                'status' => 'open',
            ]);
        }

        return $test->fresh() ?? $test;
    }

    public function markDrinkStarted(OgttTest $test, string $drinkStartedAt): OgttTest
    {
        if ($test->status !== 'baseline_logged') {
            throw ValidationException::withMessages([
                'status' => ['Record a safe fasting baseline reading before starting the 2-hour timer.'],
            ]);
        }

        $started = CarbonImmutable::parse($drinkStartedAt);
        $test->update([
            'drink_started_at' => $started,
            'status' => 'waiting',
        ]);

        SendOgttReminderJob::dispatch($test->id)->delay($started->addMinutes(120));

        return $test->fresh() ?? $test;
    }

    /** @param array{second_value: float, second_unit: string, second_source: string, second_time: string} $input */
    public function recordSecondReading(OgttTest $test, array $input): OgttTest
    {
        if ($test->status !== 'waiting' || $test->drink_started_at === null || !is_array($test->baseline)) {
            throw ValidationException::withMessages([
                'status' => ['Start the 2-hour timer after the glucose drink before logging Reading 2.'],
            ]);
        }

        $ruleSet = $this->rules->currentRuleSet();
        $secondMgdl = GlucoseUnit::toMgdl($input['second_value'], (string) $input['second_unit']);
        $secondTime = CarbonImmutable::parse((string) $input['second_time']);
        $elapsedMinutes = (int) CarbonImmutable::parse($test->drink_started_at)->diffInMinutes($secondTime, false);

        $eval = $ruleSet->ogttInterpreter->evaluateValues(
            baselineValue: $test->baseline['original_value'],
            baselineUnit: (string) $test->baseline['original_unit'],
            secondValue: $input['second_value'],
            secondUnit: (string) $input['second_unit'],
            minutesAfterDrink: max(0, $elapsedMinutes),
            baselineSource: (string) ($test->baseline['source'] ?? 'laboratory'),
            secondSource: (string) $input['second_source'],
        );

        $second = [
            'original_value' => (float) $input['second_value'],
            'original_unit' => (string) $input['second_unit'],
            'value_mgdl' => $secondMgdl,
            'source' => (string) $input['second_source'],
            'time' => (string) $input['second_time'],
            'elapsed_minutes' => $elapsedMinutes,
            'category' => $eval->twoHour?->wireValue(),
        ];

        $test->update([
            'second' => $second,
            'late' => $eval->late,
            'meter_sourced' => $eval->indicativeOnly,
            'overall_category' => $eval->overall?->wireValue(),
            'status' => 'completed',
        ]);

        return $test->fresh() ?? $test;
    }

    public function abandon(OgttTest $test, string $reason): OgttTest
    {
        if ($test->status === 'completed') {
            throw ValidationException::withMessages([
                'status' => ['Completed OGTT records cannot be abandoned.'],
            ]);
        }

        $test->update([
            'status' => 'abandoned',
            'abandon_reason' => $reason,
        ]);

        return $test->fresh() ?? $test;
    }
}
