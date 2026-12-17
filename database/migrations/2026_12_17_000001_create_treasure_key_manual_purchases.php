<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One manual grant can compensate several purchases. Preserve the original ledger entry.
        Schema::create('treasure_key_manual_purchases', function (Blueprint $table): void {
            $table->foreignId('user_product_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('treasure_key_entry_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasure_key_manual_purchases');
    }
};
