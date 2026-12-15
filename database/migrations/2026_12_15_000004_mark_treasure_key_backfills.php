<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasure_key_entries', function (Blueprint $table): void {
            // Previous purchases have no reliable live/backfill marker.
            $table->boolean('is_backfill')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('treasure_key_entries', function (Blueprint $table): void {
            $table->dropColumn('is_backfill');
        });
    }
};
