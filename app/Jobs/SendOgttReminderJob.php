<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\OgttTest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

final class SendOgttReminderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly int $ogttTestId) {}

    public function handle(): void
    {
        $test = OgttTest::query()->find($this->ogttTestId);
        if ($test === null || $test->status !== 'waiting') {
            return;
        }

        // Log reference ID only — zero health readings or PII
        Log::info('ogtt.reminder.dispatched', [
            'reference_id' => $test->reference_id,
            'status' => $test->status,
        ]);
    }
}
