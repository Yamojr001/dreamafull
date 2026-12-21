<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StartOgttRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'pregnant' => ['required', 'boolean'],
            'diagnosed' => ['required', 'boolean'],
            'unwell_today' => ['required', 'boolean'],
            'prep_confirmed' => ['required', 'boolean'],
        ];
    }
}
