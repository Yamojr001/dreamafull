<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class StoreConsentRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'consent_type' => ['sometimes', 'in:platform_terms,context_survey,doctor_share'],
            'policy_version' => ['required', 'string', 'max:32'],
            'accepted' => ['required', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $type = (string) $this->input('consent_type', 'platform_terms');
            $accepted = filter_var($this->input('accepted'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($type !== 'context_survey' && $accepted !== true) {
                $v->errors()->add('accepted', 'You must agree to the terms and privacy policy before continuing.');
            }
        });
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'accepted.accepted' => 'You must agree to the terms and privacy policy before continuing.',
        ];
    }
}
