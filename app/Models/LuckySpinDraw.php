<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LuckySpinDraw extends Model
{
    protected $fillable = ['user_id', 'request_id', 'slot', 'prize', 'is_virtual'];

    protected function casts(): array
    {
        return ['prize' => 'array', 'is_virtual' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
