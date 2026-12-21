<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OgttTest extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'reference_id',
        'user_id',
        'state',
        'age_band',
        'status',
        'eligibility',
        'baseline',
        'drink_started_at',
        'second',
        'late',
        'meter_sourced',
        'overall_category',
        'stop_alert_type',
        'abandon_reason',
        'engine_version',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'eligibility' => 'encrypted:array',
            'baseline' => 'encrypted:array',
            'second' => 'encrypted:array',
            'drink_started_at' => 'datetime',
            'late' => 'boolean',
            'meter_sourced' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
