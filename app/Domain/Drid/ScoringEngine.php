<?php

declare(strict_types=1);

namespace App\Domain\Drid;

use Carbon\CarbonImmutable;

/**
 * Authoritative DRID v2.0.0 ScoringEngine (pure integer arithmetic, zero floats in scoring).
 * Bit-for-bit parity with dreama-contracts/reference/drid_reference.py.
 */
final class ScoringEngine
{
    public function __construct(private RuleSet $rules) {}

    public function evaluate(ScreeningInput $in, CarbonImmutable $today, string $source = 'server'): ScreeningResult
    {
        $v = $this->rules->version;

        // 1. Monitoring gate
        if ($in->diagnosed) {
            return ScreeningResult::monitoring($v, $source);
        }

        // 2. Emergency gate
        if ($in->emergencySymptoms) {
            return ScreeningResult::alert('emergency', $v, $source);
        }

        // 3. Glucose alerts (whole rounded mg/dL, before pregnancy referral)
        $gMg = $in->glucoseMgdl();
        if ($gMg !== null) {
            if ($gMg < $this->rules->severeLowAlertMgdl) {
                return ScreeningResult::alert('severe_hypoglycemia', $v, $source);
            }
            if ($gMg < $this->rules->lowAlertMgdl) {
                return ScreeningResult::alert('hypoglycemia', $v, $source);
            }
            if ($gMg > $this->rules->highAlertMgdl) {
                return ScreeningResult::alert('severe_hyperglycemia', $v, $source);
            }
        }

        // 4. Pregnancy referral (no score)
        if ($in->pregnantNow === true) {
            return ScreeningResult::referral('pregnancy', 'speak_to_clinic_pregnancy', $v, $source);
        }

        // 5. Pure-integer weighted score over answered items only
        $subs = $this->rules->subscores($in);
        /** @var array<string, int> $answered */
        $answered = array_filter($subs, static fn (?int $s): bool => $s !== null);

        $W = 0;
        $T = 0;
        foreach ($answered as $key => $s10) {
            $w = $this->rules->weights[$key] ?? 0;
            $W += $w;
            $T += $w * $s10;
        }
        $score = $W > 0 ? DecimalMath::weightedScore($T, $W) : null;
        $tier = $score === null ? 0 : $this->rules->tierFor($score);
        $reasons = [];

        // 6. ADA Glucose & Diagnostic overrides (final tier = higher of DRID tier and override tier)
        $uncertain = $in->glucoseUncertain();
        $a1c10 = $in->hba1cTenths();
        $classicSet = array_values(array_unique(array_intersect($in->classicSymptoms, $this->rules->classicSymptomsCatalog)));
        $c = count($classicSet);
        $k = count(array_unique($in->supportingSymptoms));
        $hasAnySymptoms = ($c >= 1) || ($k >= 1);
        $overrideNextStep = null;

        $inDiagnostic = ($gMg !== null && $gMg >= $this->rules->diagnosticFastingMgdl && !$uncertain)
            || ($a1c10 !== null && $a1c10 >= $this->rules->diagnosticHba1cTenths)
            || ($in->ogttOverall === $this->rules->diagnosticOgttOverall);
        $randomHighSymptoms = ($gMg !== null && $gMg >= $this->rules->randomWithSymptomsMgdl
            && $in->fasted8h !== true
            && $hasAnySymptoms);
        $inPrediabetes = ($gMg !== null && $gMg >= $this->rules->fastingElevatedMgdl && $gMg < $this->rules->diagnosticFastingMgdl && !$uncertain)
            || ($in->ogttOverall === $this->rules->ogttImpairedOverall);

        if ($inDiagnostic) {
            $tier = max($tier, $this->rules->diagnosticMinTier);
            $reasons[] = 'diagnostic_range';
        } elseif ($randomHighSymptoms) {
            $tier = max($tier, $this->rules->randomWithSymptomsMinTier);
            $reasons[] = 'random_high_with_symptoms';
            if ($in->suddenOnset === true) {
                $tier = $this->rules->randomSuddenOnsetTier;
                $reasons[] = 'sudden_onset';
                $overrideNextStep = $this->rules->suddenOnsetNextStepKey;
            }
        } elseif ($inPrediabetes) {
            $tier = max($tier, $this->rules->fastingElevatedMinTier);
            $reasons[] = 'prediabetes_range';
        }

        // 7. Symptom escalation (+ provisional sudden_onset rule)
        if (!$randomHighSymptoms) {
            if ($c >= 2) {
                $tier = max($tier, 2);
                $reasons[] = 'classic_symptoms';
                if ($in->suddenOnset === true && $c >= $this->rules->suddenOnsetMinClassic) {
                    $tier = $this->rules->suddenOnsetTier;
                    $reasons[] = 'sudden_onset';
                    $overrideNextStep = $this->rules->suddenOnsetNextStepKey;
                }
            } elseif ($c === 1 || $k >= 2) {
                $tier = min($tier + 1, 3);
                $reasons[] = 'symptoms';
            }
        }

        // 8. Confidence (High: lab_ok && n>=5; Medium: n>=5 || (lab_ok && n>=3); Low otherwise)
        $labOk = false;
        if ($in->labDate !== null && ($gMg !== null || $a1c10 !== null)) {
            $todayDay = $today->startOfDay();
            $days = (int) $in->labDate->diffInDays($todayDay, false);
            $valueOk = ($a1c10 !== null) || ($gMg !== null && !$uncertain);
            $labOk = ($days >= 0 && $days <= $this->rules->labMaxAgeDays) && $valueOk;
        }
        $n = count($answered);
        $confidence = ($labOk && $n >= $this->rules->highConfMinAnswered)
            ? 'High'
            : (($n >= $this->rules->mediumConfMinAnswered || ($labOk && $n >= $this->rules->mediumConfWithLabMinAnswered))
                ? 'Medium'
                : 'Low');

        $nextStepKey = $overrideNextStep ?? $this->rules->nextStepForTier($tier);

        return ScreeningResult::make($score, $tier, $confidence, $reasons, $nextStepKey, $v, $source);
    }
}
