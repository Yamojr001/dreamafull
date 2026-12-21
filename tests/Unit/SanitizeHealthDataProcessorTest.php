<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Logging\SanitizeHealthDataProcessor;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class SanitizeHealthDataProcessorTest extends TestCase
{
    public function test_health_and_pii_fields_are_redacted_from_log_context(): void
    {
        $processor = new SanitizeHealthDataProcessor();

        $record = new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'dreama',
            level: Level::Warning,
            message: 'screening.error',
            context: [
                'reference_id' => 'DR-ABC12345',
                'engine_version' => 'drid-2.0.0',
                'phone' => '+2348031234567',
                'glucose_value' => 185,
                'answers' => ['waist_cm' => 98, 'pregnant_now' => true],
                'nested' => ['hba1c_percent' => 7.2, 'safe_code' => 'E_SYNC'],
            ],
        );

        $sanitized = $processor($record);

        $this->assertSame('DR-ABC12345', $sanitized->context['reference_id']);
        $this->assertSame('drid-2.0.0', $sanitized->context['engine_version']);
        $this->assertSame('[REDACTED]', $sanitized->context['phone']);
        $this->assertSame('[REDACTED]', $sanitized->context['glucose_value']);
        $this->assertSame('[REDACTED]', $sanitized->context['answers']);
        $this->assertSame('[REDACTED]', $sanitized->context['nested']['hba1c_percent']);
        $this->assertSame('E_SYNC', $sanitized->context['nested']['safe_code']);
    }
}
