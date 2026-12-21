<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReadingContext extends Model
{
    protected $table = 'reading_context';

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'reading_id',
        'reading_type',
        'chips',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'chips' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
