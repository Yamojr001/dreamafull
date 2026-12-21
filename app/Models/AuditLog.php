<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only staff audit log.
 * Both Eloquent hooks and DB-level triggers block UPDATE and DELETE operations.
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'staff_id',
        'role',
        'action',
        'target',
        'metadata',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('audit_logs is append-only and cannot be updated.');
        });

        static::deleting(static function (): never {
            throw new LogicException('audit_logs is append-only and cannot be deleted.');
        });
    }
}
