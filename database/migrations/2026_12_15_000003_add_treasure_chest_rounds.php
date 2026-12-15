<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insert([
            'key' => 'treasure_chest_round', 'value' => '1',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Schema::table('treasure_key_entries', function (Blueprint $table): void {
            $table->unsignedInteger('round_number')->default(1);
            $table->index(['round_number', 'user_id']);
        });
        Schema::table('treasure_chest_claims', function (Blueprint $table): void {
            $table->unsignedInteger('round_number')->default(1);
            // Keep an index starting with user_id for the MySQL foreign key.
            $table->unique(['user_id', 'round_number', 'chest_number'], 'treasure_claim_user_round_chest');
            $table->dropUnique(['user_id', 'chest_number']);
        });
    }

    public function down(): void
    {
        if ((int) DB::table('settings')->where('key', 'treasure_chest_round')->value('value') > 1) {
            throw new RuntimeException('Cannot merge treasure chest rounds after a new round has started.');
        }

        Schema::table('treasure_chest_claims', function (Blueprint $table): void {
            $table->unique(['user_id', 'chest_number']);
            $table->dropUnique('treasure_claim_user_round_chest');
            $table->dropColumn('round_number');
        });
        Schema::table('treasure_key_entries', function (Blueprint $table): void {
            $table->dropIndex(['round_number', 'user_id']);
            $table->dropColumn('round_number');
        });
        DB::table('settings')->where('key', 'treasure_chest_round')->delete();
    }
};
