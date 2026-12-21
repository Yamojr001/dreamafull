<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShareAccessLog extends Model
{
    protected $table = 'share_access_log';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'share_id',
        'doctor_id',
        'action',
        'export_code',
    ];

    /** @return BelongsTo<Share, $this> */
    public function share(): BelongsTo
    {
        return $this->belongsTo(Share::class);
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }
}
