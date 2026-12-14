<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_users', function (Blueprint $table) {
            $table->text('whatsapp')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('admin_users')->whereNotNull('whatsapp')->pluck('whatsapp')
            ->contains(fn ($value) => ! preg_match('/^[1-9][0-9]{6,14}$/D', $value))) {
            throw new RuntimeException('Reduce each WhatsApp list to one phone number before rolling back.');
        }

        Schema::table('admin_users', function (Blueprint $table) {
            $table->string('whatsapp', 15)->nullable()->change();
        });
    }
};
