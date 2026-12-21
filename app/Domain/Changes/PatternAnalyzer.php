<?php

declare(strict_types=1);

namespace App\Domain\Changes;

/**
 * Pure descriptive pattern calculator implementing Spec Section 6 ("Pattern rules").
 *
 * Emits co-occurrence counts only when total_events >= 3 and count_with_factor >= 2.
 * Never claims causality.
 */
final class PatternAnalyzer
{
    /**
     * @param list<array{signal: string, direction: string, factors: list<string>}> $events
     * @return list<array{signal: string, direction: string, factor: string, count_with_factor: int, total_events: int}>
     */
    public function analyze(array $events, ChangeRules $rules): array
    {
        /** @var array<string, int> $totals */
        $totals = [];
        /** @var array<string, array<string, int>> $factorCounts */
        $factorCounts = [];

        foreach ($events as $ev) {
            $bucket = $ev['signal'] . '|' . $ev['direction'];
            $totals[$bucket] = ($totals[$bucket] ?? 0) + 1;

            $uniqueFactors = array_values(array_unique(array_filter(
                (array) ($ev['factors'] ?? []),
                static fn ($f): bool => is_string($f) && $f !== '' && !in_array($f, ['none', 'not_sure', 'nothing_changed'], true),
            )));

            foreach ($uniqueFactors as $factor) {
                $factorCounts[$bucket][$factor] = ($factorCounts[$bucket][$factor] ?? 0) + 1;
            }
        }

        $patterns = [];
        foreach ($totals as $bucket => $total) {
            if ($total < $rules->patternMinEvents) {
                continue;
            }
            [$signal, $direction] = explode('|', $bucket, 2);
            foreach ($factorCounts[$bucket] ?? [] as $factor => $count) {
                if ($count < $rules->patternMinWithFactor) {
                    continue;
                }
                $patterns[] = [
                    'signal' => $signal,
                    'direction' => $direction,
                    'factor' => $factor,
                    'count_with_factor' => $count,
                    'total_events' => $total,
                ];
            }
        }

        usort($patterns, static function (array $a, array $b): int {
            return [$b['count_with_factor'], $b['total_events'], $a['factor']]
                <=> [$a['count_with_factor'], $a['total_events'], $b['factor']];
        });

        return $patterns;
    }
}
