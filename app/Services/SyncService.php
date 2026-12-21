<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Screening;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

final class SyncService
{
    public function __construct(
        private readonly ScreeningService $screenings,
        private readonly RuleRepository $rules,
    ) {}

    /**
     * Recomputes a batch of offline Flutter screenings on the server.
     * Server always wins; mismatches are flagged and logged with ZERO health data or PII.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array{client_uuid: string, screening: Screening, changed: bool, previous_tier: ?string}>
     */
    public function syncBatch(User $user, array $items): array
    {
        $ruleSet = $this->rules->currentRuleSet();
        $out = [];

        foreach ($items as $item) {
            $uuid = (string) $item['client_uuid'];

            // Idempotency check
            $existing = Screening::query()
                ->where('user_id', $user->id)
                ->where('client_uuid', $uuid)
                ->first();

            if ($existing !== null) {
                $out[] = [
                    'client_uuid' => $uuid,
                    'screening' => $existing,
                    'changed' => $existing->provisional_mismatch,
                    'previous_tier' => null,
                ];
                continue;
            }

            $recordedAt = CarbonImmutable::parse((string) $item['client_recorded_at']);
            $deviceRes = (array) $item['device_result'];

            $screening = $this->screenings->create(
                user: $user,
                validatedAnswers: (array) $item['answers'],
                clientUuid: $uuid,
                evaluatedAt: $recordedAt,
                source: 'server',
            );

            $serverResult = (array) $screening->result;
            $serverTier = isset($serverResult['tier_index']) && $serverResult['tier_index'] !== null
                ? $ruleSet->tierName((int) $serverResult['tier_index'])
                : null;

            $deviceTier = $deviceRes['tier'] ?? null;
            $deviceKind = $deviceRes['kind'] ?? null;
            $deviceScore = isset($deviceRes['score']) && $deviceRes['score'] !== null ? (float) $deviceRes['score'] : null;
            $serverScore = isset($serverResult['score']) && $serverResult['score'] !== null ? (float) $serverResult['score'] : null;

            $scoreDiff = ($deviceScore === null) !== ($serverScore === null)
                || ($deviceScore !== null && $serverScore !== null && abs($deviceScore - $serverScore) > 0.01);

            $changed = ($deviceKind !== $serverResult['kind'])
                || ($deviceTier !== $serverTier)
                || $scoreDiff;

            if ($changed) {
                $screening->update(['provisional_mismatch' => true]);

                // Zero health data, zero PII logged
                Log::warning('screening.sync.mismatch', [
                    'reference_id' => $screening->reference_id,
                    'engine_version' => $screening->engine_version,
                    'device_kind' => $deviceKind,
                    'server_kind' => $serverResult['kind'],
                ]);
            }

            $out[] = [
                'client_uuid' => $uuid,
                'screening' => $screening->fresh() ?? $screening,
                'changed' => $changed,
                'previous_tier' => is_string($deviceTier) ? $deviceTier : null,
            ];
        }

        return $out;
    }
}
