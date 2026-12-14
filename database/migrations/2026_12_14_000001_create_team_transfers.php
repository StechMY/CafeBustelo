<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_users', function (Blueprint $table) {
            $table->string('whatsapp', 15)->nullable();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dateTime('team_paused_at')->nullable();
        });
        Schema::create('team_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_admin_id')->unique()->constrained('admin_users');
            $table->foreignId('source_user_id')->unique()->constrained('users');
            $table->foreignId('created_by')->constrained('admin_users');
            $table->json('distribution');
            $table->timestamps();
        });
        Schema::create('team_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_transfer_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('original_root_id')->constrained('users');
            $table->foreignId('admin_id')->nullable()->constrained('admin_users');
            $table->foreignId('commission_user_id')->nullable()->constrained('users');
            $table->foreignId('assigned_by')->nullable()->constrained('admin_users');
            $table->dateTime('assigned_at')->nullable();
            $table->foreignId('restored_by')->nullable()->constrained('admin_users');
            $table->dateTime('restored_at')->nullable();
            // Superseded rows use NULL to retain history across subsequent transfers.
            $table->boolean('is_current')->nullable()->default(true);
            $table->timestamps();
            $table->unique(['user_id', 'is_current']);
            $table->index(['admin_id', 'is_current']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_assignments');
        Schema::dropIfExists('team_transfers');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('team_paused_at'));
        Schema::table('admin_users', fn (Blueprint $table) => $table->dropColumn('whatsapp'));
    }
};
