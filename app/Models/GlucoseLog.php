<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GlucoseLog extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'value_mgdl',
        'original_value',
        'original_unit',
        'context',
        'reading_source',
        'logged_at',
        'flagged',
        'context_chips',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'value_mgdl' => 'float',
            'original_value' => 'float',
            'logged_at' => 'datetime',
            'context_chips' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
