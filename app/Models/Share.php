<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Share extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'reference_id',
        'user_id',
        'doctor_id',
        'code_hash',
        'scope',
        'expires_at',
        'allow_export',
        'notify_big_changes',
        'redeemed_at',
        'revoked_at',
    ];

    /** @var list<string> */
    protected $hidden = ['code_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scope' => 'array',
            'expires_at' => 'datetime',
            'allow_export' => 'boolean',
            'notify_big_changes' => 'boolean',
            'redeemed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /** @return HasMany<ShareAccessLog, $this> */
    public function accessLogs(): HasMany
    {
        return $this->hasMany(ShareAccessLog::class);
    }

    /** @return HasMany<DoctorExport, $this> */
    public function exports(): HasMany
    {
        return $this->hasMany(DoctorExport::class);
    }
}
