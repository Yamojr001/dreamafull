<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;

final class AuditLogger
{
    /** @param array<string, mixed> $metadata */
    public function record(User $staff, string $action, ?string $target = null, array $metadata = []): AuditLog
    {
        $role = $staff->getRoleNames()->first() ?? 'staff';

        // Strip any forbidden health/PII keys before storing audit metadata
        $safeMeta = array_diff_key($metadata, array_flip([
            'answers', 'baseline', 'second', 'phone', 'email', 'password', 'glucose_value', 'hba1c_percent',
        ]));

        return AuditLog::query()->create([
            'staff_id' => $staff->id,
            'role' => (string) $role,
            'action' => $action,
            'target' => $target,
            'metadata' => $safeMeta === [] ? null : $safeMeta,
        ]);
    }
}
