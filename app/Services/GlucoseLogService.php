<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Drid\GlucoseUnit;
use App\Models\Alert;
use App\Models\GlucoseLog;
use App\Models\User;
use Illuminate\Support\Str;

final class GlucoseLogService
{
    public function __construct(
        private readonly RuleRepository $rules,
        private readonly ChangeCheckinService $checkins,
    ) {}

    /** @param array<string, mixed> $input */
    public function record(User $user, array $input): GlucoseLog
    {
        $ruleSet = $this->rules->currentRuleSet();
        $mgdl = GlucoseUnit::toMgdl((float) $input['value'], (string) $input['unit']);
        $context = (string) $input['context'];
        $source = (string) ($input['reading_source'] ?? 'meter');
        $chips = array_values(array_unique(array_filter(
            (array) ($input['context_chips'] ?? []),
            static fn ($c): bool => is_string($c) && $c !== '',
        )));

        // Extreme values ALWAYS alert regardless of context chips (Spec Section 5 & 13)
        $flagged = match (true) {
            $mgdl < $ruleSet->lowAlertMgdl => 'low',
            $mgdl > $ruleSet->highAlertMgdl => 'very_high',
            $context === 'fasting' && $mgdl > 126.0 => 'high',
            $mgdl > 180.0 => 'high',
            default => 'normal',
        };

        $log = GlucoseLog::query()->create([
            'user_id' => $user->id,
            'value_mgdl' => $mgdl,
            'original_value' => (float) $input['value'],
            'original_unit' => (string) $input['unit'],
            'context' => $context,
            'reading_source' => $source,
            'logged_at' => $input['logged_at'],
            'flagged' => $flagged,
            'context_chips' => $chips !== [] ? $chips : null,
        ]);

        if ($flagged === 'low' || $flagged === 'very_high') {
            $alertType = $mgdl < $ruleSet->severeLowAlertMgdl
                ? 'severe_hypoglycemia'
                : ($flagged === 'low' ? 'hypoglycemia' : 'severe_hyperglycemia');
            Alert::query()->create([
                'reference_id' => 'GL-' . strtoupper(Str::random(8)),
                'source_type' => 'glucose_log',
                'source_id' => $log->id,
                'type' => $alertType,
                'status' => 'open',
            ]);
        }

        $this->checkins->saveReadingChips($user, 'glucose_log', $log->id, $chips);
        $this->checkins->evaluateAfterGlucoseLog($user, $log, $chips);

        return $log;
    }
}
