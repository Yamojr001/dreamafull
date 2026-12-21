<?php

declare(strict_types=1);

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Strips all health answers, lab readings, and personal identifiers from log records.
 * Enforces Build Guide Section 5.5: "No health data in logs, error reports or analytics."
 */
final class SanitizeHealthDataProcessor implements ProcessorInterface
{
    private const FORBIDDEN_KEYS = [
        'answers', 'baseline', 'second', 'eligibility',
        'glucose_value', 'value_mgdl', 'original_value', 'hba1c_percent',
        'waist_cm', 'height_cm', 'weight_kg', 'systolic', 'diastolic',
        'pregnant_now', 'female_history', 'family_history', 'cardio_history',
        'classic_symptoms', 'supporting_symptoms', 'emergency_symptoms',
        'phone', 'email', 'password', 'code', 'totp_code', 'two_factor_secret',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(context: $this->redact($record->context));
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function redact(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_KEYS, true)) {
                $clean[$key] = '[REDACTED]';
                continue;
            }
            $clean[$key] = is_array($value) ? $this->redact($value) : $value;
        }

        return $clean;
    }
}
