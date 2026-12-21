<?php

declare(strict_types=1);

namespace App\Domain\Changes;

/**
 * Versioned thresholds for Change Check-in detection, suppression, patterns, and small-cell hiding.
 * Loaded from the live DRID rules JSON so tuning requires zero app updates (Spec Section 10).
 */
final class ChangeRules
{
    public function __construct(
        public readonly int $glucoseMinAbsMgdl = 30,
        public readonly int $glucoseMinRelPercent = 20,
        public readonly int $glucoseWindowDays = 30,
        public readonly float $hba1cMinPoints = 0.5,
        public readonly int $hba1cMinGapDays = 56,
        public readonly int $hba1cMaxGapDays = 180,
        public readonly float $weightPercent = 5.0,
        public readonly int $weightPercentWindowDays = 30,
        public readonly float $weightKg = 3.0,
        public readonly int $weightKgWindowDays = 14,
        public readonly float $bmiMinWeightPercent = 2.0,
        public readonly int $bmiWindowDays = 90,
        public readonly int $systolicMinMmhg = 20,
        public readonly int $systolicWindowDays = 30,
        public readonly int $tierMinLevels = 1,
        public readonly int $tierWindowDays = 90,
        public readonly int $cooldownDays = 14,
        public readonly int $maxPer90Days = 3,
        public readonly int $snoozeDays = 3,
        public readonly int $skipsBeforeAskingToTurnOff = 2,
        public readonly int $patternMinEvents = 3,
        public readonly int $patternMinWithFactor = 2,
        public readonly int $smallCellMin = 10,
    ) {}

    /** @param array<string, mixed> $raw */
    public static function fromRulesArray(array $raw): self
    {
        $ct = is_array($raw['change_triggers'] ?? null) ? $raw['change_triggers'] : [];
        $g = is_array($ct['glucose'] ?? null) ? $ct['glucose'] : [];
        $a = is_array($ct['hba1c'] ?? null) ? $ct['hba1c'] : [];
        $w = is_array($ct['weight'] ?? null) ? $ct['weight'] : [];
        $b = is_array($ct['bmi_category'] ?? null) ? $ct['bmi_category'] : [];
        $s = is_array($ct['systolic'] ?? null) ? $ct['systolic'] : [];
        $t = is_array($ct['tier'] ?? null) ? $ct['tier'] : [];
        $cl = is_array($raw['checkin_limits'] ?? null) ? $raw['checkin_limits'] : [];
        $pr = is_array($raw['pattern_rules'] ?? null) ? $raw['pattern_rules'] : [];

        return new self(
            glucoseMinAbsMgdl: (int) ($g['min_abs_mgdl'] ?? 30),
            glucoseMinRelPercent: (int) ($g['min_rel_percent'] ?? 20),
            glucoseWindowDays: (int) ($g['window_days'] ?? 30),
            hba1cMinPoints: (float) ($a['min_points'] ?? 0.5),
            hba1cMinGapDays: (int) ($a['min_gap_days'] ?? 56),
            hba1cMaxGapDays: (int) ($a['max_gap_days'] ?? 180),
            weightPercent: (float) ($w['percent'] ?? 5.0),
            weightPercentWindowDays: (int) ($w['percent_window_days'] ?? 30),
            weightKg: (float) ($w['kg'] ?? 3.0),
            weightKgWindowDays: (int) ($w['kg_window_days'] ?? 14),
            bmiMinWeightPercent: (float) ($b['min_weight_percent'] ?? 2.0),
            bmiWindowDays: (int) ($b['window_days'] ?? 90),
            systolicMinMmhg: (int) ($s['min_mmhg'] ?? 20),
            systolicWindowDays: (int) ($s['window_days'] ?? 30),
            tierMinLevels: (int) ($t['min_levels'] ?? 1),
            tierWindowDays: (int) ($t['window_days'] ?? 90),
            cooldownDays: (int) ($cl['cooldown_days'] ?? 14),
            maxPer90Days: (int) ($cl['max_per_90_days'] ?? 3),
            snoozeDays: (int) ($cl['snooze_days'] ?? 3),
            skipsBeforeAskingToTurnOff: (int) ($cl['skips_before_asking_to_turn_off'] ?? 2),
            patternMinEvents: (int) ($pr['min_events'] ?? 3),
            patternMinWithFactor: (int) ($pr['min_with_factor'] ?? 2),
            smallCellMin: (int) ($raw['small_cell_min'] ?? 10),
        );
    }
}
