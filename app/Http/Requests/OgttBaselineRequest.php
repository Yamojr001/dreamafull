<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Drid\GlucoseUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class OgttBaselineRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'baseline_value' => ['required', 'numeric'],
            'baseline_unit' => ['required', 'in:mmol,mgdl'],
            'baseline_source' => ['required', 'in:laboratory,meter'],
            'baseline_time' => ['required', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $val = $this->input('baseline_value');
            $unit = $this->input('baseline_unit');
            if (is_numeric($val) && in_array($unit, ['mmol', 'mgdl'], true)) {
                $mgdl = GlucoseUnit::toMgdl((float) $val, (string) $unit);
                if (!GlucoseUnit::plausible($mgdl)) {
                    $v->errors()->add('baseline_value', 'Enter a plausible blood sugar reading between 20 and 600 mg/dL.');
                }
            }
        });
    }
}
