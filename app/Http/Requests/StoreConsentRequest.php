<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StoreConsentRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'policy_version' => ['required', 'string', 'max:32'],
            'accepted' => ['required', 'boolean', 'accepted'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'accepted.accepted' => 'You must agree to the terms and privacy policy before continuing.',
        ];
    }
}
