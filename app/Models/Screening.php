<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Screening extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'reference_id',
        'user_id',
        'client_uuid',
        'state',
        'lga',
        'age_band',
        'sex',
        'answers',
        'result',
        'kind',
        'tier',
        'confidence',
        'engine_version',
        'source',
        'provisional_mismatch',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'answers' => 'encrypted:array',
            'result' => 'array',
            'provisional_mismatch' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
