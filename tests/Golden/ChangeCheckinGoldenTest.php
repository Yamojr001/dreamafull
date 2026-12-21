<?php

declare(strict_types=1);

namespace Tests\Golden;

use App\Domain\Changes\ChangeDetector;
use App\Domain\Changes\ChangeRules;
use App\Domain\Changes\PatternAnalyzer;
use App\Domain\Changes\SuppressionEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChangeCheckinGoldenTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function loadFixtures(): array
    {
        $path = dirname(__DIR__, 3) . '/dreama-contracts/fixtures/change-checkin-fixtures.json';
        self::assertFileExists($path);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    private static function loadRules(): ChangeRules
    {
        $path = dirname(__DIR__, 3) . '/dreama-contracts/rules/drid-2.0.0.json';
        /** @var array<string, mixed> $raw */
        $raw = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return ChangeRules::fromRulesArray($raw);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function detectionProvider(): iterable
    {
        foreach (self::loadFixtures()['detection_cases'] as $case) {
            yield $case['name'] => [$case['input'], $case['expect']];
        }
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function suppressionProvider(): iterable
    {
        foreach (self::loadFixtures()['suppression_cases'] as $case) {
            yield $case['name'] => [$case['input'], $case['expect']];
        }
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function directionLabelProvider(): iterable
    {
        foreach (self::loadFixtures()['direction_label_cases'] as $case) {
            yield $case['name'] => [$case['input'], $case['expect']];
        }
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function patternProvider(): iterable
    {
        foreach (self::loadFixtures()['pattern_cases'] as $case) {
            yield $case['name'] => [$case['input'], $case['expect']];
        }
    }

    #[DataProvider('detectionProvider')]
    public function test_detection_fixtures(array $input, array $expect): void
    {
        $detector = new ChangeDetector();
        $result = $detector->detect($input, self::loadRules());

        self::assertSame($expect['triggered'], $result['triggered']);
        self::assertCount(count($expect['signals']), $result['signals']);

        foreach ($expect['signals'] as $idx => $expectedSig) {
            self::assertSame($expectedSig['name'], $result['signals'][$idx]['name']);
            self::assertSame($expectedSig['direction'], $result['signals'][$idx]['direction']);
            self::assertEquals($expectedSig['from_value'], $result['signals'][$idx]['from_value']);
            self::assertEquals($expectedSig['to_value'], $result['signals'][$idx]['to_value']);
        }

        if (isset($expect['label'])) {
            self::assertSame($expect['label'], $result['label']);
        }
    }

    #[DataProvider('suppressionProvider')]
    public function test_suppression_fixtures(array $input, array $expect): void
    {
        $eval = new SuppressionEvaluator();
        $result = $eval->evaluate($input, self::loadRules());

        self::assertSame($expect['allow'], $result['allow']);
        self::assertSame($expect['reason'], $result['reason']);
        if (array_key_exists('ask_keep_checkins_on', $expect)) {
            self::assertSame($expect['ask_keep_checkins_on'], $result['ask_keep_checkins_on']);
        }
    }

    #[DataProvider('directionLabelProvider')]
    public function test_direction_label_fixtures(array $input, array $expect): void
    {
        $detector = new ChangeDetector();
        $label = $detector->classifyLabel($input['signals'], $input['answers']);

        self::assertSame($expect['label'], $label);
    }

    #[DataProvider('patternProvider')]
    public function test_pattern_fixtures(array $input, array $expect): void
    {
        $analyzer = new PatternAnalyzer();
        $patterns = $analyzer->analyze($input['events'], self::loadRules());

        self::assertSame($expect['patterns'], $patterns);
    }
}
