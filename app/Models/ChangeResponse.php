<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChangeResponse extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'change_event_id',
        'answers',
        'note',
        'closing_message_key',
        'measurement_issue_reported',
        'medication_change_reported',
        'factor_keys',
        'response_seconds',
        'answered_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'answers' => 'encrypted:array',
            'note' => 'encrypted',
            'measurement_issue_reported' => 'boolean',
            'medication_change_reported' => 'boolean',
            'factor_keys' => 'array',
            'answered_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ChangeEvent, $this> */
    public function changeEvent(): BelongsTo
    {
        return $this->belongsTo(ChangeEvent::class);
    }
}
