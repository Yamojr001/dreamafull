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
            'email' => ['required_without:username', 'nullable', 'email', 'max:191'],
            'username' => ['required_without:email', 'nullable', 'string', 'regex:/^[a-zA-Z0-9._-]{3,40}$/'],
            'language' => ['sometimes', 'in:en,ha'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'email.required_without' => 'Enter your email address or username to receive a verification code.',
            'email.email' => 'Enter a valid email address (for example amina@example.com).',
            'username.regex' => 'Usernames must be 3 to 40 characters using letters, numbers, dots, underscores, or hyphens.',
        ];
    }
}
