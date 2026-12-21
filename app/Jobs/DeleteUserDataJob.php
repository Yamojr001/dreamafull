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
use Illuminate\Support\Facades\Storage;

/**
 * NDPR right-to-erasure job: revokes tokens and erases user PII + encrypted health records,
 * including Change Check-ins, life events, reading context chips, doctor shares, and exports.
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

        $exportPaths = $user->shares()
            ->with('exports')
            ->get()
            ->flatMap(fn ($share) => $share->exports->pluck('file_ref'))
            ->filter()
            ->all();

        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();
            $user->consents()->delete();
            $user->screenings()->delete();
            $user->ogttTests()->delete();
            $user->glucoseLogs()->delete();
            $user->changeEvents()->delete();
            $user->lifeEvents()->delete();
            $user->readingContexts()->delete();
            $user->shares()->delete();
            $user->delete();
        });

        foreach ($exportPaths as $path) {
            Storage::disk('local')->delete((string) $path);
        }

        Log::info('user.data.deleted', ['user_id' => $this->userId]);
    }
}
