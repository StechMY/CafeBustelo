<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_products', function (Blueprint $table) {
            $table->boolean('handover_claim_window')->default(false);
            $table->index(['handover_claim_window', 'status', 'next_claim_at'], 'handover_claim_due');
        });
    }

    public function down(): void
    {
        Schema::table('user_products', function (Blueprint $table) {
            $table->dropIndex('handover_claim_due');
            $table->dropColumn('handover_claim_window');
        });
    }
};
