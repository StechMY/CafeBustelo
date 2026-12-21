<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('withdrawal_cards', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->unsignedBigInteger('price');
            $table->unsignedBigInteger('daily_limit');
            $table->unsignedSmallInteger('duration_days')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        foreach ([
            'green' => [1300000, 2000000],
            'red' => [2000000, 4000000],
            'yellow' => [5000000, 7000000],
            'gold' => [8000000, 15000000],
            'black' => [10000000, 20000000],
        ] as $code => [$price, $limit]) {
            DB::table('withdrawal_cards')->insert([
                'code' => $code, 'price' => $price, 'daily_limit' => $limit, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Schema::create('withdrawal_card_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('withdrawal_card_id')->constrained();
            $table->unsignedBigInteger('price');
            $table->unsignedBigInteger('daily_limit');
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'withdrawal_card_id']);
        });

        Schema::table('withdraw_requests', function (Blueprint $table) {
            $table->date('self_service_day')->nullable();
            $table->index(['user_id', 'self_service_day']);
        });

        DB::table('settings')->insert([
            'key' => 'withdrawal_cards',
            'value' => json_encode(['minimum' => 100000, 'daily_limit' => 100000]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Permission::findOrCreate('Manage:WithdrawalCard', 'admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'Manage:WithdrawalCard')->where('guard_name', 'admin')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        DB::table('settings')->where('key', 'withdrawal_cards')->delete();
        Schema::table('withdraw_requests', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'self_service_day']);
            $table->dropColumn('self_service_day');
        });
        Schema::dropIfExists('withdrawal_card_purchases');
        Schema::dropIfExists('withdrawal_cards');
    }
};
