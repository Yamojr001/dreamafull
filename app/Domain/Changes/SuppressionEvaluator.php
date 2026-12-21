<?php

declare(strict_types=1);

namespace App\Domain\Changes;

/**
 * Pure suppression and cooldown evaluator implementing Spec Section 3 ("When the app must not ask").
 */
final class SuppressionEvaluator
{
    /**
     * @param array<string, mixed> $state
     * @return array{allow: bool, reason: ?string, ask_keep_checkins_on: bool}
     */
    public function evaluate(array $state, ChangeRules $rules): array
    {
        if (!empty($state['alert_active'])) {
            return ['allow' => false, 'reason' => 'alert_active', 'ask_keep_checkins_on' => false];
        }

        $chips = (array) ($state['reading_chips'] ?? []);
        if ($chips !== []) {
            return ['allow' => false, 'reason' => 'explained_by_chip', 'ask_keep_checkins_on' => false];
        }

        if (($state['checkins_enabled'] ?? true) === false) {
            return ['allow' => false, 'reason' => 'disabled_by_user', 'ask_keep_checkins_on' => false];
        }

        if (($state['has_consent'] ?? false) === false) {
            return ['allow' => false, 'reason' => 'no_consent', 'ask_keep_checkins_on' => false];
        }

        if (!empty($state['snoozed_until_in_future'])) {
            return ['allow' => false, 'reason' => 'snoozed', 'ask_keep_checkins_on' => false];
        }

        $daysSinceLast = $state['days_since_last_prompt'] ?? null;
        if ($daysSinceLast !== null && (int) $daysSinceLast < $rules->cooldownDays) {
            return ['allow' => false, 'reason' => 'cooldown', 'ask_keep_checkins_on' => false];
        }

        $prompts90 = (int) ($state['prompts_in_90_days'] ?? 0);
        if ($prompts90 >= $rules->maxPer90Days) {
            return ['allow' => false, 'reason' => 'max_per_90_days', 'ask_keep_checkins_on' => false];
        }

        $consecutiveSkips = (int) ($state['consecutive_skips'] ?? 0);

        return [
            'allow' => true,
            'reason' => null,
            'ask_keep_checkins_on' => $consecutiveSkips >= $rules->skipsBeforeAskingToTurnOff,
        ];
    }
}
