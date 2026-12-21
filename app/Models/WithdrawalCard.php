<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WithdrawalCard extends Model
{
    protected $fillable = ['price', 'daily_limit', 'duration_days', 'is_active'];

    public function terms(): array
    {
        return $this->only(['price', 'daily_limit', 'duration_days']);
    }

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'daily_limit' => 'integer',
            'duration_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
