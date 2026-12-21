<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * NDPR right-to-erasure job: revokes tokens and erases user PII + encrypted health records.
 * Immutable audit_logs remain intact (and contain zero PII/health data).
 */
final class DeleteUserDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly int $userId) {}

    public function handle(): void
    {
        $user = User::query()->find($this->userId);
        if ($user === null) {
            return;
        }

        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();
            $user->consents()->delete();
            $user->screenings()->delete();
            $user->ogttTests()->delete();
            $user->glucoseLogs()->delete();
            $user->delete();
        });

        Log::info('user.data.deleted', ['user_id' => $this->userId]);
    }
}
