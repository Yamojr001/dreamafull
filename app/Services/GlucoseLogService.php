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
    public function __construct(private readonly RuleRepository $rules) {}

    /** @param array{value: float, unit: string, context: string, logged_at: string} $input */
    public function record(User $user, array $input): GlucoseLog
    {
        $ruleSet = $this->rules->currentRuleSet();
        $mgdl = GlucoseUnit::toMgdl((float) $input['value'], (string) $input['unit']);
        $context = (string) $input['context'];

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
            'logged_at' => $input['logged_at'],
            'flagged' => $flagged,
        ]);

        if ($flagged === 'low' || $flagged === 'very_high') {
            Alert::query()->create([
                'reference_id' => 'GL-' . strtoupper(Str::random(8)),
                'source_type' => 'glucose_log',
                'source_id' => $log->id,
                'type' => $flagged === 'low' ? 'hypoglycemia' : 'severe_hyperglycemia',
                'status' => 'open',
            ]);
        }

        return $log;
    }
}
