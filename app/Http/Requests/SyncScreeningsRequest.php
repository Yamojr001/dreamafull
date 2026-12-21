<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Drid\GlucoseUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class SyncScreeningsRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return array_merge([
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.client_uuid' => ['required', 'uuid'],
            'items.*.client_recorded_at' => ['required', 'date'],
            'items.*.answers' => ['required', 'array'],
            'items.*.device_result' => ['required', 'array'],
            'items.*.device_result.kind' => ['required', 'in:result,alert,monitoring,referral'],
            'items.*.device_result.tier' => ['nullable', 'string'],
            'items.*.device_result.score' => ['nullable', 'numeric'],
        ], StoreScreeningRequest::screeningRules('items.*.answers.'));
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            foreach ((array) $this->input('items', []) as $idx => $item) {
                $answers = (array) ($item['answers'] ?? []);
                $val = $answers['glucose_value'] ?? null;
                $unit = $answers['glucose_unit'] ?? null;
                if ($val !== null && is_numeric($val) && in_array($unit, ['mmol', 'mgdl'], true)) {
                    $mgdl = GlucoseUnit::toMgdl((float) $val, (string) $unit);
                    if (!GlucoseUnit::plausible($mgdl)) {
                        $v->errors()->add(
                            "items.{$idx}.answers.glucose_value",
                            'Blood sugar reading must convert to between 20 and 600 mg/dL.',
                        );
                    }
                }
            }
        });
    }
}
