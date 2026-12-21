<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
final class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'phone' => $this->phone,
            'language' => $this->language,
            'gender' => $this->gender,
            'state' => $this->state,
            'lga' => $this->lga,
            'status' => $this->status,
            'has_password' => $this->password !== null,
            'consent_version' => $this->consent_version,
            'consented_at' => $this->consented_at?->toIso8601String(),
            'checkins_enabled' => (bool) ($this->checkins_enabled ?? true),
            'context_survey_consented' => $this->context_survey_consented_at !== null,
            'context_survey_consented_at' => $this->context_survey_consented_at?->toIso8601String(),
            'doctor' => $this->doctor !== null ? [
                'id' => $this->doctor->id,
                'registration_number' => $this->doctor->registration_number,
                'clinic' => $this->doctor->clinic,
                'status' => $this->doctor->status,
                'verified_at' => $this->doctor->verified_at?->toIso8601String(),
            ] : null,
            'roles' => $this->getRoleNames()->values()->all(),
        ];
    }
}
