<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restore_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('cpanel_account_id')->constrained('cpanel_accounts')->cascadeOnDelete();
            $table->foreignUlid('backup_snapshot_id')->constrained('backup_snapshots')->cascadeOnDelete();
            $table->foreignUlid('rollback_snapshot_id')->nullable()->constrained('backup_snapshots')->nullOnDelete();
            $table->string('initiated_by_type', 32)->default('sso_client');
            $table->string('initiated_by_id')->nullable();
            $table->ipAddress('initiated_by_ip');
            $table->uuid('sso_jti')->nullable()->unique();
            $table->string('restore_type', 32);
            $table->string('restore_mode', 32)->default('in_place');
            $table->string('target_domain')->nullable();
            $table->string('target_database')->nullable();
            $table->json('target_paths');
            $table->string('alternate_path')->nullable();
            $table->string('status', 32)->default('pending');
            $table->text('error_log')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['cpanel_account_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restore_requests');
    }
};
