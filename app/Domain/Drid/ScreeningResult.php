<?php

declare(strict_types=1);

namespace App\Domain\Drid;

/**
 * Pure integer scoring result (score 0..100, tier 0..3 inside engine).
 * Response Resources map tier integer to display words ('Low', 'Moderate', 'High', 'Very High').
 */
final readonly class ScreeningResult
{
    /** @param list<string> $reasons */
    public function __construct(
        public string $kind,
        public string $engineVersion,
        public string $source = 'server',
        public ?string $alertType = null,
        public ?string $referralReason = null,
        public ?int $score = null,
        public ?int $tier = null,
        public ?string $confidence = null,
        public array $reasons = [],
        public ?string $nextStepKey = null,
    ) {}

    public static function monitoring(string $version, string $source = 'server'): self
    {
        return new self(kind: 'monitoring', engineVersion: $version, source: $source);
    }

    public static function alert(string $type, string $version, string $source = 'server'): self
    {
        return new self(kind: 'alert', engineVersion: $version, source: $source, alertType: $type);
    }

    public static function referral(string $reason, string $nextStepKey, string $version, string $source = 'server'): self
    {
        return new self(
            kind: 'referral',
            engineVersion: $version,
            source: $source,
            referralReason: $reason,
            nextStepKey: $nextStepKey,
        );
    }

    /** @param list<string> $reasons */
    public static function make(
        ?int $score,
        int $tier,
        string $confidence,
        array $reasons,
        string $nextStepKey,
        string $version,
        string $source = 'server',
    ): self {
        return new self(
            kind: 'result',
            engineVersion: $version,
            source: $source,
            score: $score,
            tier: $tier,
            confidence: $confidence,
            reasons: $reasons,
            nextStepKey: $nextStepKey,
        );
    }
}
