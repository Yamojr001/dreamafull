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
        $consent = Consent::query()->create([
            'user_id' => $user->id,
            'policy_version' => (string) $request->input('policy_version'),
            'accepted_at' => $acceptedAt,
            'ip_hash' => $request->ip() !== null ? hash('sha256', (string) $request->ip()) : null,
        ]);

        $user->update([
            'consent_version' => $consent->policy_version,
            'consented_at' => $acceptedAt,
        ]);

        return response()->json([
            'id' => $consent->id,
            'policy_version' => $consent->policy_version,
            'accepted_at' => $consent->accepted_at->toIso8601String(),
        ], 201);
    }
}
