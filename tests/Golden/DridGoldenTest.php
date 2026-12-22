<?php

declare(strict_types=1);

namespace Tests\Golden;

use App\Domain\Drid\DecimalMath;
use App\Domain\Drid\GlucoseUnit;
use App\Domain\Drid\RuleSet;
use App\Domain\Drid\ScoringEngine;
use App\Domain\Drid\ScreeningInput;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Verifies 100% parity with dreama-contracts/reference/drid_reference.py across all 184 golden cases.
 */
final class DridGoldenTest extends TestCase
{
    private const LOCKED_REASONS = [
        'diagnostic_range',
        'prediabetes_range',
        'random_high_with_symptoms',
        'classic_symptoms',
        'sudden_onset',
        'symptoms',
    ];

    private RuleSet $rules;
    private ScoringEngine $engine;

    /** @var array<string, mixed> */
    private array $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $contracts = rtrim((string) (getenv('DREAMA_CONTRACTS_DIR') ?: dirname(__DIR__, 3) . '/dreama-contracts'), '/');
        $this->rules = RuleSet::fromJsonFile("{$contracts}/rules/drid-2.0.0.json");
        $this->engine = new ScoringEngine($this->rules);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) file_get_contents("{$contracts}/fixtures/drid-golden-fixtures.json"), true, 512, JSON_THROW_ON_ERROR);
        $this->fixtures = $decoded;
    }

    public function test_all_117_screening_golden_cases(): void
    {
        foreach ($this->fixtures['screening_cases'] as $c) {
            $name = $c['name'];
            $exp = $c['expect'];
            $today = CarbonImmutable::parse((string) $c['today']);
            $res = $this->engine->evaluate(ScreeningInput::fromArray($c['input']), $today);

            $this->assertSame($exp['kind'], $res->kind, "{$name}: kind");

            if ($exp['kind'] === 'alert') {
                $this->assertSame($exp['alert_type'], $res->alertType, "{$name}: alert_type");
            } elseif ($exp['kind'] === 'referral') {
                $this->assertSame($exp['reason'], $res->referralReason, "{$name}: reason");
            } elseif ($exp['kind'] === 'result') {
                $this->assertSame((int) $exp['score'], $res->score, "{$name}: score");
                $actualTier = $res->tier !== null ? $this->rules->tierName($res->tier) : null;
                $this->assertSame($exp['tier'], $actualTier, "{$name}: tier");
                $this->assertSame($exp['confidence'], $res->confidence, "{$name}: confidence");
                $filteredReasons = array_values(array_intersect($res->reasons, self::LOCKED_REASONS));
                $this->assertSame($exp['reasons'], $filteredReasons, "{$name}: reasons");
            }
        }
    }

    public function test_all_22_ogtt_golden_cases(): void
    {
        $ogtt = $this->rules->ogttInterpreter;
        foreach ($this->fixtures['ogtt_cases'] as $c) {
            $name = $c['name'];
            $in = $c['input'];
            $exp = $c['expect'];
            $res = $ogtt->evaluateValues(
                baselineValue: $in['baseline_value'],
                baselineUnit: (string) $in['baseline_unit'],
                secondValue: $in['second_value'] ?? null,
                secondUnit: isset($in['second_unit']) ? (string) $in['second_unit'] : null,
                minutesAfterDrink: isset($in['minutes_after_drink']) ? (int) $in['minutes_after_drink'] : null,
            );

            $this->assertSame($exp['stop'], $res->stop, "{$name}: stop");
            if ($exp['stop'] === null) {
                $this->assertSame($exp['fasting_category'], $res->fasting?->wireValue(), "{$name}: fasting_category");
                $this->assertSame($exp['two_hour_category'], $res->twoHour?->wireValue(), "{$name}: two_hour_category");
                $this->assertSame($exp['overall'], $res->overall?->wireValue(), "{$name}: overall");
                $this->assertSame($exp['late'], $res->late, "{$name}: late");
            }
        }
    }

    public function test_all_unit_detect_convert_plausible_and_bmi_golden_cases(): void
    {
        foreach ($this->fixtures['unit_detect_cases'] as $c) {
            $this->assertSame($c['expect'], GlucoseUnit::detect($c['value']), "detect({$c['value']})");
        }
        foreach ($this->fixtures['convert_cases'] as $c) {
            $this->assertSame((int) $c['expect_mgdl'], GlucoseUnit::toMgdl($c['value'], (string) $c['unit']), "toMgdl({$c['value']}, {$c['unit']})");
        }
        foreach ($this->fixtures['plausible_cases'] as $c) {
            $this->assertSame((bool) $c['expect'], GlucoseUnit::plausible((int) $c['mgdl']), "plausible({$c['mgdl']})");
        }
        foreach ($this->fixtures['bmi_cases'] as $c) {
            $this->assertSame((int) $c['expect_bmi_tenths'], DecimalMath::bmiTenths($c['weight_kg'], (int) $c['height_cm']), "bmi({$c['weight_kg']}, {$c['height_cm']})");
        }
    }
}
