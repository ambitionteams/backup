<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whm_servers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('hostname')->unique();
            $table->unsignedInteger('ssh_port')->default(22);
            $table->unsignedInteger('whm_port')->default(2087);
            $table->string('whm_username')->default('root');
            $table->text('encrypted_whm_token');
            $table->text('encrypted_ssh_private_key');
            $table->string('ssh_runner_user')->default('backup-runner');
            $table->string('allowed_ip_cidr');
            $table->string('status', 32)->default('active')->index();
            $table->string('backup_engine', 16)->default('restic');
            $table->string('isolated_repo_prefix');
            $table->decimal('max_load_threshold', 5, 2)->default(4.00);
            $table->unsignedTinyInteger('max_concurrent_backups')->default(2);
            $table->unsignedBigInteger('account_size_limit_mb')->default(20480);
            $table->boolean('enforce_size_limit')->default(true);
            $table->string('restic_version', 64)->nullable();
            $table->string('borg_version', 64)->nullable();
            $table->decimal('last_load_avg', 6, 2)->nullable();
            $table->text('last_health_error')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('last_health_check_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whm_servers');
    }
};
