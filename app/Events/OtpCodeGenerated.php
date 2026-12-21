<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * In-memory dispatch hook for SMS/email OTP providers (Termii, Africa's Talking, Twilio, etc.).
 * Never serialized to logs.
 */
final class OtpCodeGenerated
{
    use Dispatchable;

    public function __construct(
        public readonly string $channel,
        public readonly string $destination,
        public readonly string $plainCode,
        public readonly string $language,
    ) {}
}
