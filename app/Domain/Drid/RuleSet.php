<?php

declare(strict_types=1);

namespace App\Domain\Drid;

/**
 * Pure-integer DRID v2.0.0 RuleSet loaded strictly from rules JSON.
 * Sub-scores are returned in integer tenths (s10: 0, 3, 5, 7, 10) or null.
 */
final class RuleSet
{
    /**
     * @param array<string, int> $weights
     * @param list<array{tier: int, max: int, name: string, next_step_key: string}> $tiers
     * @param list<string> $classicSymptomsCatalog
     * @param array<string, mixed> $subscoresS10
     */
    public function __construct(
        public readonly string $version,
        public readonly array $weights,
        public readonly array $tiers,
        public readonly int $severeLowAlertMgdl,
        public readonly int $lowAlertMgdl,
        public readonly int $highAlertMgdl,
        public readonly int $diagnosticFastingMgdl,
        public readonly int $diagnosticHba1cTenths,
        public readonly string $diagnosticOgttOverall,
        public readonly int $diagnosticMinTier,
        public readonly int $fastingElevatedMgdl,
        public readonly int $fastingElevatedMinTier,
        public readonly string $ogttImpairedOverall,
        public readonly int $ogttImpairedMinTier,
        public readonly int $randomWithSymptomsMgdl,
        public readonly int $randomWithSymptomsMinTier,
        public readonly int $randomSuddenOnsetTier,
        public readonly int $labMaxAgeDays,
        public readonly int $highConfMinAnswered,
        public readonly int $mediumConfMinAnswered,
        public readonly int $mediumConfWithLabMinAnswered,
        public readonly array $classicSymptomsCatalog,
        public readonly int $suddenOnsetMinClassic,
        public readonly int $suddenOnsetTier,
        public readonly string $suddenOnsetNextStepKey,
        public readonly array $subscoresS10,
        public readonly OgttInterpreter $ogttInterpreter,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $weights = [];
        foreach ($data['weights'] as $k => $v) {
            $weights[(string) $k] = (int) $v;
        }

        $tiers = [];
        foreach (array_values($data['tiers']) as $idx => $t) {
            $tiers[] = [
                'tier' => isset($t['tier']) ? (int) $t['tier'] : $idx,
                'max' => (int) $t['max'],
                'name' => (string) $t['name'],
                'next_step_key' => (string) ($t['next_step_key'] ?? ''),
            ];
        }

        $diag = (array) ($data['diagnostic_override'] ?? []);
        $gOv = (array) ($data['glucose_overrides'] ?? []);
        $conf = (array) ($data['confidence'] ?? []);
        $sudden = (array) ($data['sudden_onset'] ?? []);

        return new self(
            version: (string) $data['version'],
            weights: $weights,
            tiers: $tiers,
            severeLowAlertMgdl: (int) ($data['alerts']['severe_low_mgdl'] ?? 54),
            lowAlertMgdl: (int) $data['alerts']['low_mgdl'],
            highAlertMgdl: (int) $data['alerts']['high_mgdl'],
            diagnosticFastingMgdl: (int) ($diag['fasting_glucose_mgdl'] ?? 126),
            diagnosticHba1cTenths: (int) ($diag['hba1c_tenths'] ?? 65),
            diagnosticOgttOverall: (string) ($diag['ogtt_overall'] ?? 'diabetes'),
            diagnosticMinTier: (int) ($diag['min_tier'] ?? 2),
            fastingElevatedMgdl: (int) ($gOv['fasting_elevated_mgdl'] ?? 100),
            fastingElevatedMinTier: (int) ($gOv['fasting_elevated_min_tier'] ?? 1),
            ogttImpairedOverall: (string) ($gOv['ogtt_impaired_overall'] ?? 'prediabetes'),
            ogttImpairedMinTier: (int) ($gOv['ogtt_impaired_min_tier'] ?? 1),
            randomWithSymptomsMgdl: (int) ($gOv['random_with_symptoms_mgdl'] ?? 200),
            randomWithSymptomsMinTier: (int) ($gOv['random_with_symptoms_min_tier'] ?? 2),
            randomSuddenOnsetTier: (int) ($gOv['random_sudden_onset_tier'] ?? 3),
            labMaxAgeDays: (int) ($data['lab_max_age_days'] ?? 90),
            highConfMinAnswered: (int) ($conf['high_min_answered'] ?? 5),
            mediumConfMinAnswered: (int) ($conf['medium_min_answered'] ?? 5),
            mediumConfWithLabMinAnswered: (int) ($conf['medium_with_lab_min_answered'] ?? 3),
            classicSymptomsCatalog: array_values(array_map('strval', $data['classic_symptoms'] ?? ['urination', 'thirst', 'weight_loss', 'hunger'])),
            suddenOnsetMinClassic: (int) ($sudden['min_classic'] ?? 2),
            suddenOnsetTier: (int) ($sudden['tier'] ?? 3),
            suddenOnsetNextStepKey: (string) ($sudden['next_step_key'] ?? 'see_doctor_24_48h'),
            subscoresS10: (array) ($data['subscores_s10'] ?? []),
            ogttInterpreter: OgttInterpreter::fromRulesArray(
                $data['ogtt'],
                (int) ($data['alerts']['severe_low_mgdl'] ?? 54),
            ),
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
     * Sub-scores in integer tenths (0, 3, 5, 7, 10) or null when not answered.
     * Matches drid_reference.py subscores(i) exactly. Never reads cardio_history, state, or lga.
     *
     * @return array<string, ?int>
     */
    public function subscores(ScreeningInput $in): array
    {
        $cfg = $this->subscoresS10;
        $s = [];

        // 1. Glucose (max of fasting glucose and HbA1c; uncertain fasting glucose still counts in score)
        $cand = [];
        $gMg = $in->glucoseMgdl();
        if ($gMg !== null) {
            $cand[] = $this->evalThresholds($gMg, $cfg['glucose']['fasting_mgdl']);
        }
        $a1c10 = $in->hba1cTenths();
        if ($a1c10 !== null) {
            $cand[] = $this->evalThresholds($a1c10, $cfg['glucose']['hba1c_tenths']);
        }
        $s['glucose'] = $cand !== [] ? max($cand) : null;

        // 2. Body (max of BMI tenths and sex-specific whole-cm waist)
        $body = [];
        if ($in->heightCm !== null && $in->weightKg !== null) {
            $bmi10 = DecimalMath::bmiTenths($in->weightKg, $in->heightCm);
            $body[] = $this->evalThresholds($bmi10, $cfg['body']['bmi_tenths']);
        }
        if ($in->waistCm !== null) {
            $waistCfg = $cfg['body']['waist_cm'];
            $thr = $in->sex === 'male' ? (int) $waistCfg['male_gte'] : (int) $waistCfg['female_gte'];
            $waistRounded = DecimalMath::roundHalfUpScaled($in->waistCm, 0);
            $body[] = $waistRounded >= $thr ? (int) $waistCfg['high_s10'] : (int) $waistCfg['low_s10'];
        }
        $s['body'] = $body !== [] ? max($body) : null;

        // 3. Family history (unknown -> null)
        $s['family'] = $this->evalEnum($in->familyHistory, $cfg['family']);

        // 4. Age
        $s['age'] = $in->ageYears !== null ? $this->evalThresholds($in->ageYears, $cfg['age']) : null;

        // 5. Blood pressure (medication = 10; else requires BOTH systolic & diastolic)
        $bpCfg = $cfg['bp'];
        if ($in->onBpMedication === true) {
            $s['bp'] = (int) $bpCfg['on_medication_s10'];
        } elseif ($in->systolic !== null && $in->diastolic !== null) {
            if ($in->systolic >= (int) $bpCfg['high_systolic_gte'] || $in->diastolic >= (int) $bpCfg['high_diastolic_gte']) {
                $s['bp'] = (int) $bpCfg['high_s10'];
            } elseif ($in->systolic >= (int) $bpCfg['elevated_systolic_gte']) {
                $s['bp'] = (int) $bpCfg['elevated_s10'];
            } else {
                $s['bp'] = (int) $bpCfg['normal_s10'];
            }
        } else {
            $s['bp'] = null;
        }

        // 6. Activity
        $s['activity'] = $this->evalEnum($in->activityBand, $cfg['activity']);

        // 7. Female history (female only)
        if ($in->sex === 'female' && $in->femaleHistory !== null) {
            $s['female_hx'] = (int) $cfg['female_hx'][$in->femaleHistory ? 'yes' : 'no'];
        } else {
            $s['female_hx'] = null;
        }

        // 8. Prior high glucose (not_sure -> null)
        $s['prior_high_glucose'] = $this->evalEnum($in->priorHighGlucose, $cfg['prior_high_glucose']);

        return $s;
    }

    public function tierFor(int $score): int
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

    /** @param list<array<string, int>> $bands */
    private function evalThresholds(int $value, array $bands): int
    {
        foreach ($bands as $band) {
            if (isset($band['lt']) && $value < (int) $band['lt']) {
                return (int) $band['s10'];
            }
            if (isset($band['gte']) && $value >= (int) $band['gte']) {
                return (int) $band['s10'];
            }
        }

        return (int) $bands[array_key_last($bands)]['s10'];
    }

    /** @param array<string, ?int> $map */
    private function evalEnum(?string $value, array $map): ?int
    {
        if ($value === null || !array_key_exists($value, $map) || $map[$value] === null) {
            return null;
        }

        return (int) $map[$value];
    }
}
