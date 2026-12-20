<?php

declare(strict_types=1);

namespace App\Domain\Drid;

/**
 * Keeps tiers as integers 0..3 inside the engine; Response Resources map integers to display words.
 */
final readonly class ScreeningResult
{
    /** @param list<string> $reasons */
    public function __construct(
        public string $kind,
        public string $engineVersion,
        public string $source = 'server',
        public ?string $alertType = null,
        public ?string $referralType = null,
        public ?float $score = null,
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

    public static function referral(string $type, string $nextStepKey, string $version, string $source = 'server'): self
    {
        return new self(
            kind: 'referral',
            engineVersion: $version,
            source: $source,
            referralType: $type,
            nextStepKey: $nextStepKey,
        );
    }

    /** @param list<string> $reasons */
    public static function make(
        ?float $score,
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
