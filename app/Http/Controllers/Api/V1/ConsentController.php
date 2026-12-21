<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreConsentRequest;
use App\Models\Consent;
use Illuminate\Http\JsonResponse;

final class ConsentController extends Controller
{
    public function store(StoreConsentRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $acceptedAt = now();
        $consentType = (string) $request->input('consent_type', 'platform_terms');
        $accepted = (bool) $request->boolean('accepted');

        if ($consentType === 'context_survey' && !$accepted) {
            Consent::query()
                ->where('user_id', $user->id)
                ->where('consent_type', 'context_survey')
                ->whereNull('withdrawn_at')
                ->update(['withdrawn_at' => $acceptedAt]);

            $user->update(['context_survey_consented_at' => null]);

            return response()->json([
                'consent_type' => 'context_survey',
                'accepted' => false,
                'withdrawn_at' => $acceptedAt->toIso8601String(),
            ], 200);
        }

        $consent = Consent::query()->create([
            'user_id' => $user->id,
            'consent_type' => $consentType,
            'policy_version' => (string) $request->input('policy_version'),
            'accepted_at' => $acceptedAt,
            'ip_hash' => $request->ip() !== null ? hash('sha256', (string) $request->ip()) : null,
        ]);

        if ($consentType === 'platform_terms') {
            $user->update([
                'consent_version' => $consent->policy_version,
                'consented_at' => $acceptedAt,
            ]);
        } elseif ($consentType === 'context_survey') {
            $user->update([
                'context_survey_consented_at' => $acceptedAt,
            ]);
        }

        return response()->json([
            'id' => $consent->id,
            'consent_type' => $consent->consent_type,
            'policy_version' => $consent->policy_version,
            'accepted_at' => $consent->accepted_at->toIso8601String(),
        ], 201);
    }
}
