<?php

declare(strict_types=1);

namespace Tests\Golden;

use App\Domain\Drid\GlucoseUnit;
use App\Domain\Drid\RuleSet;
use App\Domain\Drid\ScoringEngine;
use App\Domain\Drid\ScreeningInput;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class DridGoldenTest extends TestCase
{
    private RuleSet $rules;
    private ScoringEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rules = RuleSet::fromJsonFile($this->contractsPath('rules/drid-2.0.0.json'));
        $this->engine = new ScoringEngine($this->rules);
    }

    private function contractsPath(string $relative): string
    {
        $root = getenv('DREAMA_CONTRACTS_DIR') ?: dirname(__DIR__, 3) . '/dreama-contracts';

        return rtrim($root, '/') . '/' . ltrim($relative, '/');
    }

    /** @return array<string, mixed> */
    private function loadFixture(string $relative): array
    {
        $path = $this->contractsPath($relative);
        $raw = file_get_contents($path);
        $this->assertNotFalse($raw, "Missing fixture: {$path}");

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public function test_glucose_unit_golden_fixtures(): void
    {
        $suite = $this->loadFixture('fixtures/units/glucose_units.json');
        foreach ($suite['cases'] as $c) {
            $name = $c['name'];
            $val = (float) $c['value'];
            $this->assertSame($c['expect_detect'], GlucoseUnit::detect($val), "{$name}: detect");
            $mgdl = GlucoseUnit::toMgdl($val, (string) $c['unit']);
            $this->assertEqualsWithDelta((float) $c['expect_mgdl'], $mgdl, 0.0001, "{$name}: toMgdl");
            $this->assertSame((bool) $c['expect_plausible'], GlucoseUnit::plausible($mgdl), "{$name}: plausible");
        }
    }

    public function test_ogtt_golden_fixtures(): void
    {
        $suite = $this->loadFixture('fixtures/ogtt/ogtt_cases.json');
        $ogtt = $this->rules->ogttInterpreter;

        foreach ($suite['cases'] as $c) {
            $name = $c['name'];
            $exp = $c['expect'];
            $res = $ogtt->evaluate(
                fastingMgdl: (float) $c['fasting_mgdl'],
                twoHourMgdl: isset($c['two_hour_mgdl']) ? (float) $c['two_hour_mgdl'] : null,
                elapsedMinutes: isset($c['elapsed_minutes']) ? (int) $c['elapsed_minutes'] : null,
                baselineSource: $c['baseline_source'] ?? null,
                secondSource: $c['second_source'] ?? null,
            );

            $this->assertSame($exp['fasting'], $res->fasting->wireValue(), "{$name}: fasting");
            $this->assertSame($exp['two_hour'], $res->twoHour?->wireValue(), "{$name}: two_hour");
            $this->assertSame($exp['overall'], $res->overall?->wireValue(), "{$name}: overall");
            $this->assertSame($exp['late'], $res->late, "{$name}: late");
            $this->assertSame($exp['indicative_only'], $res->indicativeOnly, "{$name}: indicative_only");
            $this->assertSame($exp['baseline_stop'], $res->baselineStopAlert, "{$name}: baseline_stop");
        }
    }

    public function test_screening_gates_alerts_overrides_and_symptoms_golden_fixtures(): void
    {
        foreach ([
            'fixtures/screening/gates_and_alerts.json',
            'fixtures/screening/overrides_and_symptoms.json',
        ] as $file) {
            $suite = $this->loadFixture($file);
            $today = CarbonImmutable::parse((string) $suite['today']);

            foreach ($suite['cases'] as $c) {
                $name = "{$file}::{$c['name']}";
                $exp = $c['expect'];
                $res = $this->engine->evaluate(ScreeningInput::fromArray($c['input']), $today);

                $this->assertSame($exp['kind'], $res->kind, "{$name}: kind");
                if (array_key_exists('alert_type', $exp)) {
                    $this->assertSame($exp['alert_type'], $res->alertType, "{$name}: alert_type");
                }
                if (array_key_exists('referral_type', $exp)) {
                    $this->assertSame($exp['referral_type'], $res->referralType, "{$name}: referral_type");
                }
                if (array_key_exists('tier', $exp)) {
                    $actualTierName = $res->tier !== null ? $this->rules->tierName($res->tier) : null;
                    $this->assertSame($exp['tier'], $actualTierName, "{$name}: tier");
                }
                if (array_key_exists('score', $exp)) {
                    if ($exp['score'] === null) {
                        $this->assertNull($res->score, "{$name}: score");
                    } else {
                        $this->assertEqualsWithDelta((float) $exp['score'], $res->score, 0.0001, "{$name}: score");
                    }
                }
                if (array_key_exists('confidence', $exp)) {
                    $this->assertSame($exp['confidence'], $res->confidence, "{$name}: confidence");
                }
                if (array_key_exists('next_step_key', $exp)) {
                    $this->assertSame($exp['next_step_key'], $res->nextStepKey, "{$name}: next_step_key");
                }
                foreach ($exp['reasons_include'] ?? [] as $r) {
                    $this->assertContains($r, $res->reasons, "{$name}: missing reason {$r}");
                }
                foreach ($exp['reasons_exclude'] ?? [] as $r) {
                    $this->assertNotContains($r, $res->reasons, "{$name}: unexpected reason {$r}");
                }
            }
        }
    }
}
