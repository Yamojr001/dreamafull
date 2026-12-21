<?php

declare(strict_types=1);

namespace App\Services;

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
    public function __construct(
        private readonly RuleRepository $repository,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array<string, mixed> $rules */
    public function createDraft(User $staff, string $version, array $rules): RuleVersion
    {
        // Validate rules parse cleanly into RuleSet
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
     * Runs the full dreama-contracts golden fixture suite against candidate rules JSON.
     *
     * @param array<string, mixed> $candidateRules
     * @return array{passed: bool, total: int, failures: list<string>}
     */
    public function runGoldenTests(array $candidateRules): array
    {
        $ruleSet = RuleSet::fromArray($candidateRules);
        $engine = new ScoringEngine($ruleSet);
        $contracts = $this->repository->contractsDir();
        $total = 0;
        $failures = [];

        // 1. Units
        $unitPath = "{$contracts}/fixtures/units/glucose_units.json";
        if (is_file($unitPath)) {
            $suite = json_decode((string) file_get_contents($unitPath), true, 512, JSON_THROW_ON_ERROR);
            foreach ($suite['cases'] as $c) {
                $total++;
                $val = (float) $c['value'];
                $mgdl = GlucoseUnit::toMgdl($val, (string) $c['unit']);
                if (GlucoseUnit::detect($val) !== $c['expect_detect']
                    || abs($mgdl - (float) $c['expect_mgdl']) > 0.0001
                    || GlucoseUnit::plausible($mgdl) !== (bool) $c['expect_plausible']) {
                    $failures[] = "units::{$c['name']}";
                }
            }
        }

        // 2. OGTT
        $ogttPath = "{$contracts}/fixtures/ogtt/ogtt_cases.json";
        if (is_file($ogttPath)) {
            $suite = json_decode((string) file_get_contents($ogttPath), true, 512, JSON_THROW_ON_ERROR);
            foreach ($suite['cases'] as $c) {
                $total++;
                $exp = $c['expect'];
                $res = $ruleSet->ogttInterpreter->evaluate(
                    fastingMgdl: (float) $c['fasting_mgdl'],
                    twoHourMgdl: isset($c['two_hour_mgdl']) ? (float) $c['two_hour_mgdl'] : null,
                    elapsedMinutes: isset($c['elapsed_minutes']) ? (int) $c['elapsed_minutes'] : null,
                    baselineSource: $c['baseline_source'] ?? null,
                    secondSource: $c['second_source'] ?? null,
                );
                if ($res->fasting->wireValue() !== $exp['fasting']
                    || $res->twoHour?->wireValue() !== $exp['two_hour']
                    || $res->overall?->wireValue() !== $exp['overall']
                    || $res->late !== $exp['late']
                    || $res->indicativeOnly !== $exp['indicative_only']
                    || $res->baselineStopAlert !== $exp['baseline_stop']) {
                    $failures[] = "ogtt::{$c['name']}";
                }
            }
        }

        // 3. Screening suites
        foreach (glob("{$contracts}/fixtures/screening/*.json") ?: [] as $file) {
            $suite = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $today = CarbonImmutable::parse((string) $suite['today']);
            foreach ($suite['cases'] as $c) {
                $total++;
                $exp = $c['expect'];
                $res = $engine->evaluate(ScreeningInput::fromArray($c['input']), $today);
                $actualTier = $res->tier !== null ? $ruleSet->tierName($res->tier) : null;

                $ok = $res->kind === $exp['kind'];
                if ($ok && array_key_exists('alert_type', $exp)) {
                    $ok = $res->alertType === $exp['alert_type'];
                }
                if ($ok && array_key_exists('referral_type', $exp)) {
                    $ok = $res->referralType === $exp['referral_type'];
                }
                if ($ok && array_key_exists('tier', $exp)) {
                    $ok = $actualTier === $exp['tier'];
                }
                if ($ok && array_key_exists('score', $exp)) {
                    $ok = $exp['score'] === null
                        ? $res->score === null
                        : ($res->score !== null && abs($res->score - (float) $exp['score']) <= 0.0001);
                }
                if ($ok && array_key_exists('confidence', $exp)) {
                    $ok = $res->confidence === $exp['confidence'];
                }
                if ($ok && array_key_exists('next_step_key', $exp)) {
                    $ok = $res->nextStepKey === $exp['next_step_key'];
                }
                foreach ($exp['reasons_include'] ?? [] as $r) {
                    if (!in_array($r, $res->reasons, true)) {
                        $ok = false;
                    }
                }
                foreach ($exp['reasons_exclude'] ?? [] as $r) {
                    if (in_array($r, $res->reasons, true)) {
                        $ok = false;
                    }
                }

                if (!$ok) {
                    $failures[] = basename($file) . "::{$c['name']}";
                }
            }
        }

        return [
            'passed' => $total > 0 && $failures === [],
            'total' => $total,
            'failures' => $failures,
        ];
    }
}
