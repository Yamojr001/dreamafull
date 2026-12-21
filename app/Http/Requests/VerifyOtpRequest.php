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
            'email' => ['required_without:username', 'nullable', 'email', 'max:191'],
            'username' => ['required_without:email', 'nullable', 'string', 'regex:/^[a-zA-Z0-9._-]{3,40}$/'],
            'code' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
            'language' => ['sometimes', 'in:en,ha'],
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'gender' => ['sometimes', 'nullable', 'in:male,female'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'email.required_without' => 'Enter your email address or username.',
            'email.email' => 'Enter a valid email address.',
            'code.regex' => 'Enter the 6-digit verification code sent to your email.',
        ];
    }
}
