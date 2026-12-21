<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OgttTest;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OgttTest */
final class OgttTestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $baseline = is_array($this->baseline) ? $this->baseline : null;
        $second = is_array($this->second) ? $this->second : null;
        $dueAt = $this->drink_started_at !== null
            ? CarbonImmutable::parse($this->drink_started_at)->addMinutes(120)->toIso8601String()
            : null;

        return [
            'reference_id' => $this->reference_id,
            'status' => $this->status,
            'baseline_mgdl' => $baseline['value_mgdl'] ?? null,
            'baseline_original_value' => $baseline['original_value'] ?? null,
            'baseline_original_unit' => $baseline['original_unit'] ?? null,
            'baseline_category' => $baseline['category'] ?? null,
            'second_mgdl' => $second['value_mgdl'] ?? null,
            'second_original_value' => $second['original_value'] ?? null,
            'second_original_unit' => $second['original_unit'] ?? null,
            'second_category' => $second['category'] ?? null,
            'drink_started_at' => $this->drink_started_at?->toIso8601String(),
            'due_at' => $dueAt,
            'late' => (bool) $this->late,
            'meter_sourced' => (bool) $this->meter_sourced,
            'indicative_note_key' => $this->meter_sourced ? 'ogtt.indicative_only' : null,
            'late_note_key' => $this->late ? 'ogtt.late_note' : null,
            'overall_category' => $this->overall_category,
            'stop_alert_type' => $this->stop_alert_type,
            'abandon_reason' => $this->abandon_reason,
            'engine_version' => $this->engine_version,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
