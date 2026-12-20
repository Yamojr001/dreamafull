<?php

declare(strict_types=1);

namespace App\Domain\Drid;

use Carbon\CarbonImmutable;

/**
 * Pure value object for DRID evaluation.
 * Profile analytics fields (state, lga) are intentionally excluded; cardio_history is never read by ScoringEngine.
 */
final readonly class ScreeningInput
{
    /**
     * @param list<string> $classicSymptoms
     * @param list<string> $supportingSymptoms
     */
    public function __construct(
        public bool $diagnosed,
        public bool $emergencySymptoms,
        public ?int $ageYears = null,
        public ?string $sex = null,
        public ?bool $pregnantNow = null,
        public ?float $heightCm = null,
        public ?float $weightKg = null,
        public ?float $waistCm = null,
        public ?string $familyHistory = null,
        public ?string $priorHighGlucose = null,
        public ?int $systolic = null,
        public ?int $diastolic = null,
        public ?bool $onBpMedication = null,
        public ?string $activityBand = null,
        public ?bool $femaleHistory = null,
        public ?string $cardioHistory = null,
        public ?float $glucoseValue = null,
        public ?string $glucoseUnit = null,
        public ?bool $fasted8h = null,
        public ?float $hba1cPercent = null,
        public ?CarbonImmutable $labDate = null,
        public ?bool $readingContextIssue = null,
        public ?string $readingSource = null,
        public array $classicSymptoms = [],
        public array $supportingSymptoms = [],
        public ?bool $suddenOnset = null,
        public bool $hasDiabetesRangeOgtt = false,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            diagnosed: (bool) ($data['diagnosed'] ?? false),
            emergencySymptoms: (bool) ($data['emergency_symptoms'] ?? false),
            ageYears: isset($data['age_years']) ? (int) $data['age_years'] : null,
            sex: isset($data['sex']) ? (string) $data['sex'] : null,
            pregnantNow: array_key_exists('pregnant_now', $data) && $data['pregnant_now'] !== null ? (bool) $data['pregnant_now'] : null,
            heightCm: isset($data['height_cm']) ? (float) $data['height_cm'] : null,
            weightKg: isset($data['weight_kg']) ? (float) $data['weight_kg'] : null,
            waistCm: isset($data['waist_cm']) ? (float) $data['waist_cm'] : null,
            familyHistory: isset($data['family_history']) ? (string) $data['family_history'] : null,
            priorHighGlucose: isset($data['prior_high_glucose']) ? (string) $data['prior_high_glucose'] : null,
            systolic: isset($data['systolic']) ? (int) $data['systolic'] : null,
            diastolic: isset($data['diastolic']) ? (int) $data['diastolic'] : null,
            onBpMedication: array_key_exists('on_bp_medication', $data) && $data['on_bp_medication'] !== null ? (bool) $data['on_bp_medication'] : null,
            activityBand: isset($data['activity_band']) ? (string) $data['activity_band'] : null,
            femaleHistory: array_key_exists('female_history', $data) && $data['female_history'] !== null ? (bool) $data['female_history'] : null,
            cardioHistory: isset($data['cardio_history']) ? (string) $data['cardio_history'] : null,
            glucoseValue: isset($data['glucose_value']) ? (float) $data['glucose_value'] : null,
            glucoseUnit: isset($data['glucose_unit']) ? (string) $data['glucose_unit'] : null,
            fasted8h: array_key_exists('fasted_8h', $data) && $data['fasted_8h'] !== null ? (bool) $data['fasted_8h'] : null,
            hba1cPercent: isset($data['hba1c_percent']) ? (float) $data['hba1c_percent'] : null,
            labDate: isset($data['lab_date']) ? CarbonImmutable::parse((string) $data['lab_date']) : null,
            readingContextIssue: array_key_exists('reading_context_issue', $data) && $data['reading_context_issue'] !== null ? (bool) $data['reading_context_issue'] : null,
            readingSource: isset($data['reading_source']) ? (string) $data['reading_source'] : null,
            classicSymptoms: array_values(array_map('strval', $data['classic_symptoms'] ?? [])),
            supportingSymptoms: array_values(array_map('strval', $data['supporting_symptoms'] ?? [])),
            suddenOnset: array_key_exists('sudden_onset', $data) && $data['sudden_onset'] !== null ? (bool) $data['sudden_onset'] : null,
            hasDiabetesRangeOgtt: (bool) ($data['has_diabetes_range_ogtt'] ?? false),
        );
    }

    public function glucoseMgdl(): ?float
    {
        if ($this->glucoseValue === null || $this->glucoseUnit === null) {
            return null;
        }

        return GlucoseUnit::toMgdl($this->glucoseValue, $this->glucoseUnit);
    }

    public function readingUncertain(): bool
    {
        return $this->readingContextIssue === true;
    }

    public function hasRecentLab(CarbonImmutable $today, int $maxAgeDays): bool
    {
        $hasLabVal = $this->glucoseMgdl() !== null || $this->hba1cPercent !== null;
        if (!$hasLabVal || $this->readingUncertain() || $this->labDate === null) {
            return false;
        }

        $ageDays = $this->labDate->diffInDays($today, false);

        return $ageDays >= 0 && $ageDays <= $maxAgeDays;
    }

    public function inDiagnosticRange(float $fastingThreshold = 126.0, float $hba1cThreshold = 6.5): bool
    {
        $g = $this->glucoseMgdl();
        $fastingDiag = $g !== null && $this->fasted8h === true && $g >= $fastingThreshold;
        $hba1cDiag = $this->hba1cPercent !== null && $this->hba1cPercent >= $hba1cThreshold;

        return $fastingDiag || $hba1cDiag || $this->hasDiabetesRangeOgtt;
    }
}
