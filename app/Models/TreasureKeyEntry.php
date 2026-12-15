<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TreasureKeyEntry extends Model
{
    protected $fillable = ['user_id', 'round_number', 'invited_user_id', 'user_product_id', 'keys', 'admin_user_id', 'remarks', 'is_backfill'];

    protected function casts(): array
    {
        return ['keys' => 'integer', 'is_backfill' => 'boolean'];
    }

    public function invitee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_user_id');
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(UserProduct::class, 'user_product_id')->withTrashed();
    }
}
