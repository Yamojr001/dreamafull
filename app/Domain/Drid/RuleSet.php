<?php

declare(strict_types=1);

namespace App\Domain\Drid;

final class RuleSet
{
    /**
     * @param array<string, float> $weights
     * @param list<array{tier: int, max: float, name: string, next_step_key: string}> $tiers
     * @param list<string> $classicSymptomsCatalog
     * @param array<string, mixed> $subscoreSpecs
     */
    public function __construct(
        public readonly string $version,
        public readonly array $weights,
        public readonly array $tiers,
        public readonly float $lowAlertMgdl,
        public readonly float $highAlertMgdl,
        public readonly float $diagnosticFastingMgdl,
        public readonly float $diagnosticHba1cPercent,
        public readonly int $diagnosticMinTier,
        public readonly int $labMaxAgeDays,
        public readonly int $mediumMinAnsweredItems,
        public readonly array $classicSymptomsCatalog,
        public readonly int $suddenOnsetMinClassic,
        public readonly int $suddenOnsetTier,
        public readonly string $suddenOnsetNextStepKey,
        public readonly array $subscoreSpecs,
        public readonly OgttInterpreter $ogttInterpreter,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $weights = [];
        foreach ($data['weights'] as $k => $v) {
            $weights[(string) $k] = (float) $v;
        }

        $tiers = [];
        foreach (array_values($data['tiers']) as $idx => $t) {
            $tiers[] = [
                'tier' => isset($t['tier']) ? (int) $t['tier'] : $idx,
                'max' => (float) $t['max'],
                'name' => (string) $t['name'],
                'next_step_key' => (string) ($t['next_step_key'] ?? ''),
            ];
        }

        return new self(
            version: (string) $data['version'],
            weights: $weights,
            tiers: $tiers,
            lowAlertMgdl: (float) $data['alerts']['low_mgdl'],
            highAlertMgdl: (float) $data['alerts']['high_mgdl'],
            diagnosticFastingMgdl: (float) ($data['diagnostic_override']['fasting_glucose_mgdl'] ?? 126.0),
            diagnosticHba1cPercent: (float) ($data['diagnostic_override']['hba1c_percent'] ?? 6.5),
            diagnosticMinTier: (int) ($data['diagnostic_override']['min_tier'] ?? 2),
            labMaxAgeDays: (int) ($data['lab_max_age_days'] ?? 90),
            mediumMinAnsweredItems: (int) ($data['confidence']['medium_min_answered_items'] ?? 5),
            classicSymptomsCatalog: array_values(array_map('strval', $data['classic_symptoms'] ?? ['urination', 'thirst', 'weight_loss', 'hunger'])),
            suddenOnsetMinClassic: (int) ($data['sudden_onset']['min_classic'] ?? 2),
            suddenOnsetTier: (int) ($data['sudden_onset']['tier'] ?? 3),
            suddenOnsetNextStepKey: (string) ($data['sudden_onset']['next_step_key'] ?? 'see_doctor_24_48h'),
            subscoreSpecs: (array) ($data['subscores'] ?? []),
            ogttInterpreter: OgttInterpreter::fromRulesArray($data['ogtt']),
        );
    }

    public static function fromJsonFile(string $path): self
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("Unable to read rules file: {$path}");
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return self::fromArray($decoded);
    }

    /**
     * Evaluates sub-scores strictly from rules JSON. Never reads collect-only fields (cardio_history, state, lga).
     *
     * @return array<string, ?float>
     */
    public function subscores(ScreeningInput $in): array
    {
        $result = [];
        foreach ($this->subscoreSpecs as $key => $spec) {
            if (!is_array($spec) || ($spec['status'] ?? null) === 'PENDING_DRID_V2_SPEC') {
                continue;
            }

            $type = $spec['type'] ?? null;
            if ($key === 'prior_high_glucose' && $type === 'enum') {
                $val = $in->priorHighGlucose;
                $map = $spec['map'];
                $result[$key] = ($val !== null && array_key_exists($val, $map) && $map[$val] !== null)
                    ? (float) $map[$val]
                    : null;
            } elseif ($type === 'enum') {
                $val = $this->enumValueFor($key, $in);
                $map = $spec['map'];
                $result[$key] = ($val !== null && array_key_exists($val, $map) && $map[$val] !== null)
                    ? (float) $map[$val]
                    : null;
            } elseif ($type === 'bands') {
                $num = $this->numericValueFor($key, $in);
                $result[$key] = $num === null ? null : $this->evalBands($num, $spec['bands']);
            }
        }

        return $result;
    }

    public function tierFor(float $score): int
    {
        foreach ($this->tiers as $t) {
            if ($score <= $t['max']) {
                return $t['tier'];
            }
        }

        return $this->tiers[array_key_last($this->tiers)]['tier'];
    }

    public function tierName(int $tier): string
    {
        foreach ($this->tiers as $t) {
            if ($t['tier'] === $tier) {
                return $t['name'];
            }
        }

        return $this->tiers[array_key_last($this->tiers)]['name'];
    }

    public function nextStepForTier(int $tier): string
    {
        foreach ($this->tiers as $t) {
            if ($t['tier'] === $tier) {
                return $t['next_step_key'];
            }
        }

        return $this->tiers[array_key_last($this->tiers)]['next_step_key'];
    }

    /**
     * @param array<string, float> $answered
     * @return list<string>
     */
    public function reasonsFor(array $answered): array
    {
        $reasons = [];
        foreach ($answered as $key => $val) {
            $spec = $this->subscoreSpecs[$key] ?? null;
            if (!is_array($spec)) {
                continue;
            }
            $threshold = (float) ($spec['reason_threshold'] ?? 0.5);
            $reasonKey = $spec['reason_key'] ?? null;
            if (is_string($reasonKey) && $val >= $threshold) {
                $reasons[] = $reasonKey;
            }
        }

        return $reasons;
    }

    private function enumValueFor(string $key, ScreeningInput $in): ?string
    {
        return match ($key) {
            'family' => $in->familyHistory,
            'activity' => $in->activityBand,
            'female_hx' => ($in->sex === 'female' && $in->femaleHistory !== null) ? ($in->femaleHistory ? 'yes' : 'no') : null,
            default => null,
        };
    }

    private function numericValueFor(string $key, ScreeningInput $in): ?float
    {
        return match ($key) {
            'age' => $in->ageYears !== null ? (float) $in->ageYears : null,
            'glucose' => $in->readingUncertain() ? null : $in->glucoseMgdl(),
            default => null,
        };
    }

    /** @param list<array<string, mixed>> $bands */
    private function evalBands(float $value, array $bands): ?float
    {
        foreach ($bands as $band) {
            $geMin = !isset($band['min']) || $value >= (float) $band['min'];
            $leMax = !isset($band['max']) || $value <= (float) $band['max'];
            if ($geMin && $leMax) {
                return (float) $band['score'];
            }
        }

        return null;
    }
}
