<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Drid\GlucoseUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class OgttSecondReadingRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'second_value' => ['required', 'numeric'],
            'second_unit' => ['required', 'in:mmol,mgdl'],
            'second_source' => ['required', 'in:laboratory,meter'],
            'second_time' => ['required', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $val = $this->input('second_value');
            $unit = $this->input('second_unit');
            if (is_numeric($val) && in_array($unit, ['mmol', 'mgdl'], true)) {
                $mgdl = GlucoseUnit::toMgdl((float) $val, (string) $unit);
                if (!GlucoseUnit::plausible($mgdl)) {
                    $v->errors()->add('second_value', 'Enter a plausible 2-hour blood sugar reading between 20 and 600 mg/dL.');
                }
            }
        });
    }
}
