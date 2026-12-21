<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ChangeEvent extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'reference_id',
        'user_id',
        'state',
        'age_band',
        'signals',
        'label',
        'status',
        'snooze_count',
        'snoozed_until',
        'retested_within_30d',
        'retest_tier_delta',
        'expires_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'signals' => 'array',
            'snoozed_until' => 'datetime',
            'retested_within_30d' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasOne<ChangeResponse, $this> */
    public function response(): HasOne
    {
        return $this->hasOne(ChangeResponse::class);
    }
}
