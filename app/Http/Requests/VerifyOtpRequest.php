<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class VerifyOtpRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:191'],
            'code' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
            'language' => ['sometimes', 'in:en,ha'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'email.required' => 'Enter the email address where your verification code was sent.',
            'email.email' => 'Enter a valid email address.',
            'code.regex' => 'Enter the 6-digit verification code sent to your email.',
        ];
    }
}
