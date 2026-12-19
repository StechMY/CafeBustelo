<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lucky_spin_draws', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->unsignedTinyInteger('slot');
            $table->json('prize');
            $table->boolean('is_virtual');
            $table->timestamps();
            $table->unique(['user_id', 'request_id']);
            $table->index(['is_virtual', 'slot']);
        });

        Schema::table('purchase_coupons', function (Blueprint $table): void {
            $table->foreignId('lucky_spin_draw_id')->nullable()->unique()->constrained()->nullOnDelete();
        });

        DB::table('settings')->insertOrIgnore([
            'key' => 'lucky_spin', 'value' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insertOrIgnore([
            'name' => 'Manage:LuckySpin', 'guard_name' => 'admin', 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('purchase_coupons', fn (Blueprint $table) => $table->dropConstrainedForeignId('lucky_spin_draw_id'));
        Schema::dropIfExists('lucky_spin_draws');
        DB::table('settings')->where('key', 'lucky_spin')->delete();
        DB::table('permissions')->where(['name' => 'Manage:LuckySpin', 'guard_name' => 'admin'])->delete();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
