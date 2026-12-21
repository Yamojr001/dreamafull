<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\GlucoseLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GlucoseLog */
final class GlucoseLogResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'value_mgdl' => (float) $this->value_mgdl,
            'original_value' => (float) $this->original_value,
            'original_unit' => $this->original_unit,
            'context' => $this->context,
            'reading_source' => $this->reading_source ?? 'meter',
            'context_chips' => $this->context_chips ?? [],
            'logged_at' => $this->logged_at?->toIso8601String(),
            'flagged' => $this->flagged,
        ];
    }
}
