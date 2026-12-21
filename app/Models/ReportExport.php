<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReportExport extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'requested_by',
        'type',
        'format',
        'status',
        'filters',
        'file_path',
        'completed_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'completed_at' => 'datetime',
        ];
    }
}
