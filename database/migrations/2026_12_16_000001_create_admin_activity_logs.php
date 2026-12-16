<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_activity_logs', function (Blueprint $table): void {
            $table->id();
            // Keep the actor and subject identifiable even after a rename or deletion.
            $table->unsignedBigInteger('admin_id')->index();
            $table->string('admin_username');
            $table->ipAddress('ip_address')->nullable();
            $table->string('event', 24);
            $table->string('subject_type', 100);
            $table->unsignedBigInteger('subject_id');
            $table->string('subject_label')->nullable();
            $table->json('differences');
            $table->timestamp('created_at')->index();
            $table->index(['subject_type', 'subject_id']);
        });

        Permission::findOrCreate('View:AdminActivityLog', 'admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('guard_name', 'admin')->where('name', 'View:AdminActivityLog')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Schema::dropIfExists('admin_activity_logs');
    }
};
