<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Screening;
use App\Services\RuleRepository;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * THE ONLY PLACE where DRID integer tiers (0..3) are mapped to display words ('Low', 'Moderate', 'High', 'Very High').
 *
 * @mixin Screening
 */
final class ScreeningResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $res */
        $res = (array) $this->result;
        $ruleSet = app(RuleRepository::class)->currentRuleSet();

        $tierWord = isset($res['tier_index']) && $res['tier_index'] !== null
            ? $ruleSet->tierName((int) $res['tier_index'])
            : $this->tier;

        return [
            'reference_id' => $this->reference_id,
            'result' => [
                'kind' => $res['kind'] ?? $this->kind,
                'alert_type' => $res['alert_type'] ?? null,
                'referral_type' => $res['referral_type'] ?? null,
                'score' => $res['score'] ?? null,
                'tier' => $tierWord,
                'confidence' => $res['confidence'] ?? $this->confidence,
                'reasons' => $res['reasons'] ?? [],
                'next_step_key' => $res['next_step_key'] ?? null,
                'engine_version' => $res['engine_version'] ?? $this->engine_version,
                'source' => $res['source'] ?? $this->source,
            ],
            'provisional_mismatch' => (bool) $this->provisional_mismatch,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
