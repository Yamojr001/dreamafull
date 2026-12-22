<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Drid\DecimalMath;
use App\Domain\Drid\GlucoseUnit;
use App\Domain\Drid\RuleSet;
use App\Domain\Drid\ScoringEngine;
use App\Domain\Drid\ScreeningInput;
use App\Models\RuleVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RulePublishingService
{
    private const LOCKED_REASONS = [
        'diagnostic_range',
        'prediabetes_range',
        'random_high_with_symptoms',
        'classic_symptoms',
        'sudden_onset',
        'symptoms',
    ];

    public function __construct(
        private readonly RuleRepository $repository,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array<string, mixed> $rules */
    public function createDraft(User $staff, string $version, array $rules): RuleVersion
    {
        RuleSet::fromArray($rules);

        $rv = RuleVersion::query()->create([
            'version' => $version,
            'status' => 'draft',
            'rules' => $rules,
            'created_by' => $staff->id,
        ]);

        $this->audit->record($staff, 'rule.draft_created', $rv->version, ['rule_id' => $rv->id]);

        return $rv;
    }

    public function submitForReview(User $staff, RuleVersion $rv): RuleVersion
    {
        $report = $this->runGoldenTests($rv->rules);
        $rv->update(['golden_test_report' => $report]);

        if (!$report['passed']) {
            throw ValidationException::withMessages([
                'golden_tests' => ['Golden test suite failed; fix rule errors before submitting for review.'],
            ]);
        }

        $rv->update(['status' => 'in_review']);
        $this->audit->record($staff, 'rule.submitted', $rv->version, [
            'total_cases' => $report['total'],
            'passed' => true,
        ]);

        return $rv->fresh() ?? $rv;
    }

    public function approve(User $clinician, RuleVersion $rv): RuleVersion
    {
        if ($rv->status !== 'in_review') {
            throw ValidationException::withMessages([
                'status' => ['Only rules in review can be approved.'],
            ]);
        }

        $report = $this->runGoldenTests($rv->rules);
        if (!$report['passed']) {
            throw ValidationException::withMessages([
                'golden_tests' => ['Golden tests must pass before clinician approval.'],
            ]);
        }

        $rv->update([
            'status' => 'approved',
            'approved_by' => $clinician->id,
            'golden_test_report' => $report,
        ]);

        $this->audit->record($clinician, 'rule.approved', $rv->version, ['total_cases' => $report['total']]);

        return $rv->fresh() ?? $rv;
    }

    public function publish(User $clinician, RuleVersion $rv): RuleVersion
    {
        if ($rv->status !== 'approved' || $rv->approved_by === null) {
            throw ValidationException::withMessages([
                'status' => ['Rule version must have clinician approval before publishing.'],
            ]);
        }

        $report = $this->runGoldenTests($rv->rules);
        if (!$report['passed']) {
            throw ValidationException::withMessages([
                'golden_tests' => ['Golden test verification failed at publish time.'],
            ]);
        }

        DB::transaction(function () use ($rv, $report): void {
            RuleVersion::query()->where('status', 'live')->update(['status' => 'retired']);
            $rv->update([
                'status' => 'live',
                'published_at' => now(),
                'golden_test_report' => $report,
            ]);
        });

        $this->audit->record($clinician, 'rule.published', $rv->version, ['total_cases' => $report['total']]);

        return $rv->fresh() ?? $rv;
    }

    /**
     * Runs all 184 locked cases in dreama-contracts/fixtures/drid-golden-fixtures.json against candidate rules JSON.
     *
     * @param array<string, mixed> $candidateRules
     * @return array{passed: bool, total: int, failures: list<string>}
     */
    public function runGoldenTests(array $candidateRules): array
    {
        $ruleSet = RuleSet::fromArray($candidateRules);
        $engine = new ScoringEngine($ruleSet);
        $path = $this->repository->contractsDir() . '/fixtures/drid-golden-fixtures.json';

        if (!is_file($path)) {
            return ['passed' => false, 'total' => 0, 'failures' => ['Missing drid-golden-fixtures.json']];
        }

        /** @var array<string, mixed> $data */
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $total = 0;
        $failures = [];

        foreach ($data['screening_cases'] as $c) {
            $total++;
            $exp = $c['expect'];
            $res = $engine->evaluate(ScreeningInput::fromArray($c['input']), CarbonImmutable::parse((string) $c['today']));
            $ok = $res->kind === $exp['kind'];

            if ($ok && $exp['kind'] === 'alert') {
                $ok = $res->alertType === $exp['alert_type'];
            } elseif ($ok && $exp['kind'] === 'referral') {
                $ok = $res->referralReason === $exp['reason'];
            } elseif ($ok && $exp['kind'] === 'result') {
                $tierName = $res->tier !== null ? $ruleSet->tierName($res->tier) : null;
                $filtered = array_values(array_intersect($res->reasons, self::LOCKED_REASONS));
                $ok = ($res->score === (int) $exp['score'])
                    && ($tierName === $exp['tier'])
                    && ($res->confidence === $exp['confidence'])
                    && ($filtered === $exp['reasons']);
            }
            if (!$ok) {
                $failures[] = "screening::{$c['name']}";
            }
        }

        foreach ($data['ogtt_cases'] as $c) {
            $total++;
            $in = $c['input'];
            $exp = $c['expect'];
            $res = $ruleSet->ogttInterpreter->evaluateValues(
                baselineValue: $in['baseline_value'],
                baselineUnit: (string) $in['baseline_unit'],
                secondValue: $in['second_value'] ?? null,
                secondUnit: isset($in['second_unit']) ? (string) $in['second_unit'] : null,
                minutesAfterDrink: isset($in['minutes_after_drink']) ? (int) $in['minutes_after_drink'] : null,
            );
            $ok = $res->stop === $exp['stop'];
            if ($ok && $exp['stop'] === null) {
                $ok = ($res->fasting?->wireValue() === $exp['fasting_category'])
                    && ($res->twoHour?->wireValue() === $exp['two_hour_category'])
                    && ($res->overall?->wireValue() === $exp['overall'])
                    && ($res->late === $exp['late']);
            }
            if (!$ok) {
                $failures[] = "ogtt::{$c['name']}";
            }
        }

        foreach ($data['unit_detect_cases'] as $c) {
            $total++;
            if (GlucoseUnit::detect($c['value']) !== $c['expect']) {
                $failures[] = "unit_detect::{$c['value']}";
            }
        }
        foreach ($data['convert_cases'] as $c) {
            $total++;
            if (GlucoseUnit::toMgdl($c['value'], (string) $c['unit']) !== (int) $c['expect_mgdl']) {
                $failures[] = "convert::{$c['value']}";
            }
        }
        foreach ($data['plausible_cases'] as $c) {
            $total++;
            if (GlucoseUnit::plausible((int) $c['mgdl']) !== (bool) $c['expect']) {
                $failures[] = "plausible::{$c['mgdl']}";
            }
        }
        foreach ($data['bmi_cases'] as $c) {
            $total++;
            if (DecimalMath::bmiTenths($c['weight_kg'], (int) $c['height_cm']) !== (int) $c['expect_bmi_tenths']) {
                $failures[] = "bmi::{$c['weight_kg']}/{$c['height_cm']}";
            }
        }

        return [
            'passed' => $total > 0 && $failures === [],
            'total' => $total,
            'failures' => $failures,
        ];
    }
}
