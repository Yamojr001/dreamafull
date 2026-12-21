<?php

declare(strict_types=1);

namespace App\Domain\Changes;

use App\Domain\Drid\GlucoseUnit;
use Carbon\CarbonImmutable;

/**
 * Pure change detection, direction labeling, and deterministic closing-message selection
 * implementing Dreama Change Check-in Spec Sections 3 & 4.
 *
 * Never mutates risk scores and never suppresses alerts.
 */
final class ChangeDetector
{
    /**
     * Evaluates comparable reading pairs and combines all triggered signals into one check-in.
     *
     * @param array<string, mixed> $comparison
     * @return array{triggered: bool, signals: list<array<string, mixed>>, label: string}
     */
    public function detect(array $comparison, ChangeRules $rules): array
    {
        $signals = [];

        if (is_array($comparison['fasting_glucose'] ?? null)) {
            $sig = $this->detectFastingGlucose($comparison['fasting_glucose'], $rules);
            if ($sig !== null) {
                $signals[] = $sig;
            }
        }

        if (is_array($comparison['hba1c'] ?? null)) {
            $sig = $this->detectHba1c($comparison['hba1c'], $rules);
            if ($sig !== null) {
                $signals[] = $sig;
            }
        }

        if (is_array($comparison['weight'] ?? null)) {
            $sig = $this->detectWeight($comparison['weight'], $rules);
            if ($sig !== null) {
                $signals[] = $sig;
            }
        }

        if (is_array($comparison['bmi'] ?? null)) {
            $sig = $this->detectBmiCategory($comparison['bmi'], $rules);
            if ($sig !== null) {
                $signals[] = $sig;
            }
        }

        if (is_array($comparison['systolic'] ?? null)) {
            $sig = $this->detectSystolic($comparison['systolic'], $rules);
            if ($sig !== null) {
                $signals[] = $sig;
            }
        }

        if (is_array($comparison['risk_tier'] ?? null)) {
            $sig = $this->detectRiskTier($comparison['risk_tier'], $rules);
            if ($sig !== null) {
                $signals[] = $sig;
            }
        }

        return [
            'triggered' => $signals !== [],
            'signals' => $signals,
            'label' => $signals !== [] ? $this->classifyLabel($signals) : 'neutral',
        ];
    }

    /**
     * Descriptive label only (improved | needs_attention | neutral).
     *
     * @param list<array<string, mixed>> $signals
     * @param array<string, mixed> $answers
     */
    public function classifyLabel(array $signals, array $answers = []): string
    {
        $hasNeedsAttention = false;
        $hasImproved = false;

        foreach ($signals as $sig) {
            $name = (string) ($sig['name'] ?? '');
            $dir = (string) ($sig['direction'] ?? '');
            $from = (float) ($sig['from_value'] ?? 0);
            $to = (float) ($sig['to_value'] ?? 0);

            if ($name === 'fasting_glucose') {
                if ($dir === 'fall') {
                    if ($to < 70.0) {
                        $hasNeedsAttention = true;
                    } elseif ($from >= 100.0) {
                        $hasImproved = true;
                    }
                } elseif ($dir === 'rise') {
                    $hasNeedsAttention = true;
                }
            } elseif ($name === 'hba1c') {
                if ($dir === 'rise') {
                    $hasNeedsAttention = true;
                } elseif ($dir === 'fall') {
                    $hasImproved = true;
                }
            } elseif ($name === 'weight') {
                if ($dir === 'loss') {
                    $intent = (string) ($answers['weight_intent'] ?? '');
                    if ($intent === 'on_purpose') {
                        $hasImproved = true;
                    } elseif ($intent === 'not_on_purpose') {
                        $hasNeedsAttention = true;
                    }
                }
            } elseif ($name === 'bmi_category' || $name === 'risk_tier') {
                if ($dir === 'up') {
                    $hasNeedsAttention = true;
                } elseif ($dir === 'down') {
                    $hasImproved = true;
                }
            } elseif ($name === 'systolic_bp') {
                if ($dir === 'rise') {
                    $hasNeedsAttention = true;
                } elseif ($dir === 'fall') {
                    if ($to < 90.0) {
                        $hasNeedsAttention = true;
                    } else {
                        $hasImproved = true;
                    }
                }
            }
        }

        if ($hasNeedsAttention) {
            return 'needs_attention';
        }

        return $hasImproved ? 'improved' : 'neutral';
    }

    /**
     * Picks the single fixed closing message key defined in Spec Section 4.
     *
     * @param list<array<string, mixed>> $signals
     * @param array<string, mixed> $answers
     */
    public function closingMessageKey(array $signals, array $answers, string $label): string
    {
        foreach ($signals as $sig) {
            if (($sig['name'] ?? '') === 'fasting_glucose' && ($sig['direction'] ?? '') === 'fall' && (float) ($sig['to_value'] ?? 999) < 70.0) {
                return 'glucose_low_attention';
            }
        }

        $meds = array_values(array_diff((array) ($answers['medication'] ?? []), ['none', 'not_sure']));
        if ($meds !== []) {
            return 'medication_change_reported';
        }

        $meas = array_values(array_diff((array) ($answers['measurement'] ?? []), ['nothing_changed', 'not_sure']));
        if ($meas !== []) {
            return 'measurement_issue_reported';
        }

        $hasRiseOrTierUp = false;
        foreach ($signals as $sig) {
            if (
                (($sig['name'] ?? '') === 'fasting_glucose' && ($sig['direction'] ?? '') === 'rise')
                || (($sig['name'] ?? '') === 'risk_tier' && ($sig['direction'] ?? '') === 'up')
            ) {
                $hasRiseOrTierUp = true;
            }
        }
        if ($hasRiseOrTierUp && ($answers['feeling'] ?? null) === 'worse') {
            return 'rise_feeling_worse';
        }

        if ($label === 'improved') {
            return 'improvement_progress';
        }

        return 'default_added_to_history';
    }

    /**
     * @param array<string, mixed> $pair
     * @return array<string, mixed>|null
     */
    private function detectFastingGlucose(array $pair, ChangeRules $rules): ?array
    {
        $prev = $pair['previous'] ?? null;
        $curr = $pair['current'] ?? null;
        if (!is_array($prev) || !is_array($curr)) {
            return null;
        }

        // Compare like with like: fasting with fasting, same device type where known
        if (($prev['context'] ?? 'fasting') !== 'fasting' || ($curr['context'] ?? 'fasting') !== 'fasting') {
            return null;
        }
        $prevSource = $prev['source'] ?? null;
        $currSource = $curr['source'] ?? null;
        if ($prevSource !== null && $currSource !== null && $prevSource !== $currSource) {
            return null;
        }

        $days = $this->daysBetween((string) $prev['date'], (string) $curr['date']);
        if ($days < 0 || $days > $rules->glucoseWindowDays) {
            return null;
        }

        $prevMg = GlucoseUnit::toMgdl((float) $prev['value'], (string) ($prev['unit'] ?? 'mgdl'));
        $currMg = GlucoseUnit::toMgdl((float) $curr['value'], (string) ($curr['unit'] ?? 'mgdl'));
        $absDiff = abs($currMg - $prevMg);

        if ($prevMg <= 0 || $absDiff < $rules->glucoseMinAbsMgdl) {
            return null;
        }
        // Integer-exact relative percent check: absDiff / prevMg >= minRelPercent / 100
        if ($absDiff * 100 < $prevMg * $rules->glucoseMinRelPercent) {
            return null;
        }

        return [
            'name' => 'fasting_glucose',
            'direction' => $currMg > $prevMg ? 'rise' : 'fall',
            'from_value' => $prevMg,
            'to_value' => $currMg,
            'from_date' => (string) $prev['date'],
            'to_date' => (string) $curr['date'],
            'unit' => 'mg/dL',
        ];
    }

    /**
     * @param array<string, mixed> $pair
     * @return array<string, mixed>|null
     */
    private function detectHba1c(array $pair, ChangeRules $rules): ?array
    {
        $prev = $pair['previous'] ?? null;
        $curr = $pair['current'] ?? null;
        if (!is_array($prev) || !is_array($curr)) {
            return null;
        }

        $days = $this->daysBetween((string) $prev['date'], (string) $curr['date']);
        if ($days < $rules->hba1cMinGapDays || $days > $rules->hba1cMaxGapDays) {
            return null;
        }

        $prevT = (int) round(((float) $prev['value']) * 10);
        $currT = (int) round(((float) $curr['value']) * 10);
        $minT = (int) round($rules->hba1cMinPoints * 10);
        if (abs($currT - $prevT) < $minT) {
            return null;
        }

        return [
            'name' => 'hba1c',
            'direction' => $currT > $prevT ? 'rise' : 'fall',
            'from_value' => (float) $prev['value'],
            'to_value' => (float) $curr['value'],
            'from_date' => (string) $prev['date'],
            'to_date' => (string) $curr['date'],
            'unit' => '%',
        ];
    }

    /**
     * @param array<string, mixed> $pair
     * @return array<string, mixed>|null
     */
    private function detectWeight(array $pair, ChangeRules $rules): ?array
    {
        $prev = $pair['previous'] ?? null;
        $curr = $pair['current'] ?? null;
        if (!is_array($prev) || !is_array($curr)) {
            return null;
        }

        $days = $this->daysBetween((string) $prev['date'], (string) $curr['date']);
        if ($days < 0) {
            return null;
        }

        $prevKg = (float) $prev['value'];
        $currKg = (float) $curr['value'];
        if ($prevKg <= 0.0) {
            return null;
        }

        $absKg = abs($currKg - $prevKg);
        $pct = ($absKg / $prevKg) * 100.0;

        $meetsPct = $days <= $rules->weightPercentWindowDays && $pct + 1e-9 >= $rules->weightPercent;
        $meetsKg = $days <= $rules->weightKgWindowDays && $absKg + 1e-9 >= $rules->weightKg;

        if (!$meetsPct && !$meetsKg) {
            return null;
        }

        return [
            'name' => 'weight',
            'direction' => $currKg > $prevKg ? 'gain' : 'loss',
            'from_value' => round($prevKg, 1),
            'to_value' => round($currKg, 1),
            'from_date' => (string) $prev['date'],
            'to_date' => (string) $curr['date'],
            'unit' => 'kg',
        ];
    }

    /**
     * @param array<string, mixed> $pair
     * @return array<string, mixed>|null
     */
    private function detectBmiCategory(array $pair, ChangeRules $rules): ?array
    {
        $prev = $pair['previous'] ?? null;
        $curr = $pair['current'] ?? null;
        if (!is_array($prev) || !is_array($curr)) {
            return null;
        }

        $days = $this->daysBetween((string) $prev['date'], (string) $curr['date']);
        if ($days < 0 || $days > $rules->bmiWindowDays) {
            return null;
        }

        $prevBmi = (float) $prev['bmi'];
        $currBmi = (float) $curr['bmi'];
        $prevCat = $this->bmiBand($prevBmi);
        $currCat = $this->bmiBand($currBmi);
        if ($prevCat === $currCat) {
            return null;
        }

        $prevWt = (float) ($prev['weight_kg'] ?? 0);
        $currWt = (float) ($curr['weight_kg'] ?? 0);
        if ($prevWt <= 0.0) {
            return null;
        }
        $wtPct = (abs($currWt - $prevWt) / $prevWt) * 100.0;
        if ($wtPct + 1e-9 < $rules->bmiMinWeightPercent) {
            return null;
        }

        return [
            'name' => 'bmi_category',
            'direction' => $currCat > $prevCat ? 'up' : 'down',
            'from_value' => round($prevBmi, 1),
            'to_value' => round($currBmi, 1),
            'from_date' => (string) $prev['date'],
            'to_date' => (string) $curr['date'],
            'unit' => 'kg/m2',
        ];
    }

    /**
     * @param array<string, mixed> $pair
     * @return array<string, mixed>|null
     */
    private function detectSystolic(array $pair, ChangeRules $rules): ?array
    {
        $prev = $pair['previous'] ?? null;
        $curr = $pair['current'] ?? null;
        if (!is_array($prev) || !is_array($curr)) {
            return null;
        }

        $days = $this->daysBetween((string) $prev['date'], (string) $curr['date']);
        if ($days < 0 || $days > $rules->systolicWindowDays) {
            return null;
        }

        $prevSys = (int) round((float) $prev['value']);
        $currSys = (int) round((float) $curr['value']);
        if (abs($currSys - $prevSys) < $rules->systolicMinMmhg) {
            return null;
        }

        return [
            'name' => 'systolic_bp',
            'direction' => $currSys > $prevSys ? 'rise' : 'fall',
            'from_value' => $prevSys,
            'to_value' => $currSys,
            'from_date' => (string) $prev['date'],
            'to_date' => (string) $curr['date'],
            'unit' => 'mmHg',
        ];
    }

    /**
     * @param array<string, mixed> $pair
     * @return array<string, mixed>|null
     */
    private function detectRiskTier(array $pair, ChangeRules $rules): ?array
    {
        $prev = $pair['previous'] ?? null;
        $curr = $pair['current'] ?? null;
        if (!is_array($prev) || !is_array($curr)) {
            return null;
        }

        $days = $this->daysBetween((string) $prev['date'], (string) $curr['date']);
        if ($days < 0 || $days > $rules->tierWindowDays) {
            return null;
        }

        $prevIdx = (int) $prev['tier_index'];
        $currIdx = (int) $curr['tier_index'];
        if (abs($currIdx - $prevIdx) < $rules->tierMinLevels) {
            return null;
        }

        return [
            'name' => 'risk_tier',
            'direction' => $currIdx > $prevIdx ? 'up' : 'down',
            'from_value' => $prevIdx,
            'to_value' => $currIdx,
            'from_tier' => (string) ($prev['tier_name'] ?? ''),
            'to_tier' => (string) ($curr['tier_name'] ?? ''),
            'from_date' => (string) $prev['date'],
            'to_date' => (string) $curr['date'],
        ];
    }

    private function bmiBand(float $bmi): int
    {
        return match (true) {
            $bmi >= 30.0 => 2,
            $bmi >= 25.0 => 1,
            default => 0,
        };
    }

    private function daysBetween(string $fromDate, string $toDate): int
    {
        $from = CarbonImmutable::parse($fromDate)->startOfDay();
        $to = CarbonImmutable::parse($toDate)->startOfDay();

        return (int) $from->diffInDays($to, false);
    }
}
