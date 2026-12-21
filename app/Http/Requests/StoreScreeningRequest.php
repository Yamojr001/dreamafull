<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Drid\GlucoseUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Validates every field in Build Guide Section 3 with actionable error messages.
 * The API never guesses glucose units: an explicit unit is mandatory and implausible values are rejected.
 */
final class StoreScreeningRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public static function screeningRules(string $prefix = ''): array
    {
        return [
            "{$prefix}diagnosed" => ['required', 'boolean'],
            "{$prefix}emergency_symptoms" => ['required', 'boolean'],
            "{$prefix}age_years" => ['nullable', 'integer', 'min:18', 'max:120'],
            "{$prefix}sex" => ['nullable', 'in:male,female'],
            "{$prefix}pregnant_now" => ['nullable', 'boolean'],
            "{$prefix}height_cm" => ['nullable', 'numeric', 'min:80', 'max:260'],
            "{$prefix}weight_kg" => ['nullable', 'numeric', 'min:25', 'max:350'],
            "{$prefix}waist_cm" => ['nullable', 'numeric', 'min:40', 'max:220'],
            "{$prefix}family_history" => ['nullable', 'in:parent_or_sibling,other_relative,none,unknown'],
            "{$prefix}prior_high_glucose" => ['nullable', 'in:yes,no,not_sure'],
            "{$prefix}systolic" => ['nullable', 'integer', 'min:60', 'max:280'],
            "{$prefix}diastolic" => ['nullable', 'integer', 'min:30', 'max:180'],
            "{$prefix}on_bp_medication" => ['nullable', 'boolean'],
            "{$prefix}activity_band" => ['nullable', 'in:under_60,60_to_149,150_plus'],
            "{$prefix}female_history" => ['nullable', 'boolean'],
            "{$prefix}cardio_history" => ['nullable', 'in:yes,no,not_sure'],
            "{$prefix}glucose_value" => ['nullable', 'numeric'],
            "{$prefix}glucose_unit" => ['nullable', 'required_with:' . $prefix . 'glucose_value', 'in:mmol,mgdl'],
            "{$prefix}fasted_8h" => ['nullable', 'boolean'],
            "{$prefix}hba1c_percent" => ['nullable', 'numeric', 'min:3', 'max:18'],
            "{$prefix}lab_date" => ['nullable', 'date', 'before_or_equal:today'],
            "{$prefix}reading_context_issue" => ['nullable', 'boolean'],
            "{$prefix}reading_source" => ['nullable', 'in:laboratory,meter'],
            "{$prefix}context_chips" => ['sometimes', 'array'],
            "{$prefix}context_chips.*" => ['string', 'in:new_meter,not_fasted,ill_today,stressed,travelled'],
            "{$prefix}classic_symptoms" => ['sometimes', 'array'],
            "{$prefix}classic_symptoms.*" => ['in:urination,thirst,weight_loss,hunger'],
            "{$prefix}supporting_symptoms" => ['sometimes', 'array'],
            "{$prefix}supporting_symptoms.*" => ['in:fatigue,blurred_vision,slow_healing,tingling,infections'],
            "{$prefix}sudden_onset" => ['nullable', 'boolean'],
            "{$prefix}ogtt_overall" => ['nullable', 'in:normal,prediabetes,diabetes'],
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::screeningRules();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'age_years.min' => 'Dreama is for adults aged 18 to 120. Enter an age of 18 or older.',
            'age_years.max' => 'Enter an age between 18 and 120.',
            'waist_cm.min' => 'Enter a waist measurement between 40 cm and 220 cm.',
            'waist_cm.max' => 'Enter a waist measurement between 40 cm and 220 cm.',
            'glucose_unit.required_with' => 'Select whether your blood sugar reading is in mmol/L or mg/dL.',
            'lab_date.before_or_equal' => 'The lab test date cannot be in the future.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $val = $this->input('glucose_value');
            $unit = $this->input('glucose_unit');
            if ($val !== null && is_numeric($val) && in_array($unit, ['mmol', 'mgdl'], true)) {
                $mgdl = GlucoseUnit::toMgdl((float) $val, (string) $unit);
                if (!GlucoseUnit::plausible($mgdl)) {
                    $v->errors()->add(
                        'glucose_value',
                        'Check your blood sugar reading: after unit conversion it must be between 20 and 600 mg/dL (1.2 to 33.3 mmol/L).',
                    );
                }
            }
        });
    }
}
