<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_snapshots', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('cpanel_account_id')->constrained('cpanel_accounts')->cascadeOnDelete();
            $table->foreignUlid('storage_repository_id')->constrained('storage_repositories')->cascadeOnDelete();
            $table->string('engine', 16)->default('restic');
            $table->string('restic_snapshot_id', 64);
            $table->string('short_id', 16);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->unsignedInteger('files_new')->default(0);
            $table->unsignedInteger('files_changed')->default(0);
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->string('status', 32)->default('running');
            $table->boolean('is_rollback_point')->default(false);
            $table->timestamp('checksum_verified_at')->nullable();
            $table->json('domain_manifest')->nullable();
            $table->json('database_manifest')->nullable();
            $table->json('tags')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('snapshot_time')->useCurrent();
            $table->timestamps();

            $table->index(['cpanel_account_id', 'snapshot_time']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_snapshots');
    }
};
