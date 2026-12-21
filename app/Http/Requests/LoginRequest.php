<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class LoginRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'email' => ['required_without:username', 'nullable', 'email', 'max:191'],
            'username' => ['required_without:email', 'nullable', 'string', 'regex:/^[a-zA-Z0-9._-]{3,40}$/'],
            'password' => ['required', 'string'],
            'otp_code' => ['nullable', 'string', 'regex:/^[0-9]{6}$/'],
            'totp_code' => ['nullable', 'string', 'regex:/^[0-9]{6}$/'],
            'backup_code' => ['nullable', 'string', 'max:32'],
            'language' => ['sometimes', 'in:en,ha'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'email.required_without' => 'Enter your email address or username.',
            'otp_code.regex' => 'Enter the 6-digit verification code sent to your email.',
        ];
    }
}
