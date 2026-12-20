<?php

declare(strict_types=1);

namespace App\Domain\Drid;

use Carbon\CarbonImmutable;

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

        // 3. Glucose alerts (before pregnancy referral)
        $g = $in->glucoseMgdl();
        if ($g !== null && $g < $this->rules->lowAlertMgdl) {
            return ScreeningResult::alert('hypoglycemia', $v, $source);
        }
        if ($g !== null && $g > $this->rules->highAlertMgdl) {
            return ScreeningResult::alert('severe_hyperglycemia', $v, $source);
        }

        // 4. Pregnancy referral (no score)
        if ($in->pregnantNow === true) {
            return ScreeningResult::referral('pregnancy', 'speak_to_clinic_pregnancy', $v, $source);
        }

        // 5. Weighted float score over answered items only
        $subs = $this->rules->subscores($in);
        /** @var array<string, float> $answered */
        $answered = array_filter($subs, static fn (?float $s): bool => $s !== null);
        $weights = $this->rules->weights;

        $top = 0.0;
        $bottom = 0.0;
        foreach ($answered as $key => $s) {
            $w = $weights[$key] ?? 0.0;
            $top += $w * $s;
            $bottom += $w;
        }
        $score = $bottom > 0.0 ? (100.0 * $top / $bottom) : null;

        $tier = $score === null ? 0 : $this->rules->tierFor($score);
        $reasons = $this->rules->reasonsFor($answered);

        // 6. Diagnostic override
        $inDiag = $in->inDiagnosticRange(
            $this->rules->diagnosticFastingMgdl,
            $this->rules->diagnosticHba1cPercent,
        );
        if ($inDiag && !$in->readingUncertain()) {
            $tier = max($tier, $this->rules->diagnosticMinTier);
            $reasons[] = 'diagnostic_range';
        }

        // 7. Symptom escalation (+ provisional sudden_onset rule)
        $classicSet = array_values(array_unique(array_intersect($in->classicSymptoms, $this->rules->classicSymptomsCatalog)));
        $classicCount = count($classicSet);
        $overrideNextStep = null;

        if ($classicCount >= 2) {
            $tier = max($tier, 2);
            $reasons[] = 'classic_symptoms';
            if ($in->suddenOnset === true && $classicCount >= $this->rules->suddenOnsetMinClassic) {
                $tier = $this->rules->suddenOnsetTier;
                $reasons[] = 'sudden_onset';
                $overrideNextStep = $this->rules->suddenOnsetNextStepKey;
            }
        } elseif ($classicCount === 1 || count($in->supportingSymptoms) >= 2) {
            $tier = min($tier + 1, 3);
            $reasons[] = 'symptoms';
        }

        // 8. Confidence
        $confidence = $this->confidence($in, $answered, $today);
        $nextStepKey = $overrideNextStep ?? $this->rules->nextStepForTier($tier);

        return ScreeningResult::make($score, $tier, $confidence, $reasons, $nextStepKey, $v, $source);
    }

    /** @param array<string, float> $answered */
    private function confidence(ScreeningInput $in, array $answered, CarbonImmutable $today): string
    {
        if ($in->hasRecentLab($today, $this->rules->labMaxAgeDays)) {
            return 'High';
        }
        if (count($answered) >= $this->rules->mediumMinAnsweredItems) {
            return 'Medium';
        }

        return 'Low';
    }
}
