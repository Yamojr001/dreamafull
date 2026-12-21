<?php

declare(strict_types=1);

namespace App\Domain\Drid;

use Carbon\CarbonImmutable;

/**
 * Pure value object for DRID v2.0.0 evaluation.
 * Profile analytics fields (state, lga) are excluded; cardio_history and reading_source are never scored.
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
        public ?int $heightCm = null,
        public int|float|string|null $weightKg = null,
        public int|float|string|null $waistCm = null,
        public ?string $familyHistory = null,
        public ?string $priorHighGlucose = null,
        public ?int $systolic = null,
        public ?int $diastolic = null,
        public ?bool $onBpMedication = null,
        public ?string $activityBand = null,
        public ?bool $femaleHistory = null,
        public ?string $cardioHistory = null,
        public int|float|string|null $glucoseValue = null,
        public ?string $glucoseUnit = null,
        public ?bool $fasted8h = null,
        public int|float|string|null $hba1cPercent = null,
        public ?CarbonImmutable $labDate = null,
        public ?bool $readingContextIssue = null,
        public ?string $readingSource = null,
        public array $classicSymptoms = [],
        public array $supportingSymptoms = [],
        public ?bool $suddenOnset = null,
        public ?string $ogttOverall = null,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $ogttOverall = isset($data['ogtt_overall']) ? (string) $data['ogtt_overall'] : null;
        if ($ogttOverall === null && !empty($data['has_diabetes_range_ogtt'])) {
            $ogttOverall = 'diabetes';
        }

        return new self(
            diagnosed: (bool) ($data['diagnosed'] ?? false),
            emergencySymptoms: (bool) ($data['emergency_symptoms'] ?? false),
            ageYears: isset($data['age_years']) ? (int) $data['age_years'] : null,
            sex: isset($data['sex']) ? (string) $data['sex'] : null,
            pregnantNow: array_key_exists('pregnant_now', $data) && $data['pregnant_now'] !== null ? (bool) $data['pregnant_now'] : null,
            heightCm: isset($data['height_cm']) ? DecimalMath::roundHalfUpScaled($data['height_cm'], 0) : null,
            weightKg: $data['weight_kg'] ?? null,
            waistCm: $data['waist_cm'] ?? null,
            familyHistory: isset($data['family_history']) ? (string) $data['family_history'] : null,
            priorHighGlucose: isset($data['prior_high_glucose']) ? (string) $data['prior_high_glucose'] : null,
            systolic: isset($data['systolic']) ? (int) $data['systolic'] : null,
            diastolic: isset($data['diastolic']) ? (int) $data['diastolic'] : null,
            onBpMedication: array_key_exists('on_bp_medication', $data) && $data['on_bp_medication'] !== null ? (bool) $data['on_bp_medication'] : null,
            activityBand: isset($data['activity_band']) ? (string) $data['activity_band'] : null,
            femaleHistory: array_key_exists('female_history', $data) && $data['female_history'] !== null ? (bool) $data['female_history'] : null,
            cardioHistory: isset($data['cardio_history']) ? (string) $data['cardio_history'] : null,
            glucoseValue: $data['glucose_value'] ?? null,
            glucoseUnit: isset($data['glucose_unit']) ? (string) $data['glucose_unit'] : null,
            fasted8h: array_key_exists('fasted_8h', $data) && $data['fasted_8h'] !== null ? (bool) $data['fasted_8h'] : null,
            hba1cPercent: $data['hba1c_percent'] ?? null,
            labDate: isset($data['lab_date']) ? CarbonImmutable::parse((string) $data['lab_date'])->startOfDay() : null,
            readingContextIssue: array_key_exists('reading_context_issue', $data) && $data['reading_context_issue'] !== null ? (bool) $data['reading_context_issue'] : null,
            readingSource: isset($data['reading_source']) ? (string) $data['reading_source'] : null,
            classicSymptoms: array_values(array_map('strval', $data['classic_symptoms'] ?? [])),
            supportingSymptoms: array_values(array_map('strval', $data['supporting_symptoms'] ?? [])),
            suddenOnset: array_key_exists('sudden_onset', $data) && $data['sudden_onset'] !== null ? (bool) $data['sudden_onset'] : null,
            ogttOverall: $ogttOverall,
        );
    }

    public function glucoseMgdl(): ?int
    {
        if ($this->glucoseValue === null || $this->glucoseUnit === null) {
            return null;
        }

        return GlucoseUnit::toMgdl($this->glucoseValue, $this->glucoseUnit);
    }

    public function hba1cTenths(): ?int
    {
        if ($this->hba1cPercent === null) {
            return null;
        }

        return DecimalMath::hba1cTenths($this->hba1cPercent);
    }

    /**
     * Matches drid_reference.py glucose_uncertain(i):
     * Uncertain when fasted_8h is not true (including null) OR reading_context_issue is true.
     * Note: HbA1c is NEVER uncertain.
     */
    public function glucoseUncertain(): bool
    {
        if ($this->glucoseValue === null) {
            return false;
        }

        return ($this->fasted8h !== true) || ($this->readingContextIssue === true);
    }
}
