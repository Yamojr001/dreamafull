<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class RequestOtpRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required_without:email', 'nullable', 'string', 'regex:/^\+?[0-9]{10,15}$/'],
            'email' => ['required_without:phone', 'nullable', 'email', 'max:191'],
            'language' => ['sometimes', 'in:en,ha'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a valid Nigerian or international phone number (10 to 15 digits, e.g. +2348031234567).',
            'phone.required_without' => 'Enter either your phone number or your email address to receive a code.',
        ];
    }
}
