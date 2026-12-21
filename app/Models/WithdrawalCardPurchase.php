<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WithdrawalCardPurchase extends Model
{
    protected $fillable = ['user_id', 'withdrawal_card_id', 'price', 'daily_limit', 'expires_at'];

    protected function casts(): array
    {
        return ['price' => 'integer', 'daily_limit' => 'integer', 'expires_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function card(): BelongsTo
    {
        return $this->belongsTo(WithdrawalCard::class, 'withdrawal_card_id');
    }
}
