<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    protected function prepareForValidation(): void
    {
        if ($this->has('username') && is_string($this->input('username'))) {
            $trimmed = strtolower(trim($this->input('username')));
            $this->merge(['username' => $trimmed === '' ? null : $trimmed]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $userId = $this->user()?->id;

        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'username' => [
                'sometimes',
                'nullable',
                'string',
                'regex:/^[a-z0-9._-]{3,40}$/',
                Rule::unique('users', 'username')->ignore($userId),
            ],
            'gender' => ['sometimes', 'nullable', 'in:male,female'],
            'language' => ['sometimes', 'in:en,ha'],
            'state' => ['sometimes', 'nullable', 'string', 'max:64'],
            'lga' => ['sometimes', 'nullable', 'string', 'max:96'],
            'checkins_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'username.regex' => 'Username must be 3 to 40 characters using letters, numbers, dots, underscores, or hyphens.',
            'username.unique' => 'That username is already taken. Choose a different username.',
            'gender.in' => 'Gender must be Male or Female.',
        ];
    }
}
