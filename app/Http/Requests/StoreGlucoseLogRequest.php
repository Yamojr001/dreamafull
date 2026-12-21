<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Drid\GlucoseUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class StoreGlucoseLogRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'value' => ['required', 'numeric'],
            'unit' => ['required', 'in:mmol,mgdl'],
            'context' => ['required', 'in:fasting,after_meal,random,bedtime'],
            'reading_source' => ['sometimes', 'in:laboratory,meter'],
            'context_chips' => ['sometimes', 'array'],
            'context_chips.*' => ['string', 'in:new_meter,not_fasted,ill_today,stressed,travelled'],
            'logged_at' => ['required', 'date', 'before_or_equal:now'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $val = $this->input('value');
            $unit = $this->input('unit');
            if (is_numeric($val) && in_array($unit, ['mmol', 'mgdl'], true)) {
                $mgdl = GlucoseUnit::toMgdl((float) $val, (string) $unit);
                if (!GlucoseUnit::plausible($mgdl)) {
                    $v->errors()->add('value', 'Check your reading: it must convert to between 20 and 600 mg/dL.');
                }
            }
        });
    }
}
