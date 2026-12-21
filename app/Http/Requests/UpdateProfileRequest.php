<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'language' => ['sometimes', 'in:en,ha'],
            'state' => ['sometimes', 'nullable', 'string', 'max:64'],
            'lga' => ['sometimes', 'nullable', 'string', 'max:96'],
        ];
    }
}
