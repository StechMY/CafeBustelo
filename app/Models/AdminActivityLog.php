<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'admin_id', 'admin_username', 'ip_address', 'event',
        'subject_type', 'subject_id', 'subject_label', 'differences',
    ];

    protected function casts(): array
    {
        return ['differences' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }
}
