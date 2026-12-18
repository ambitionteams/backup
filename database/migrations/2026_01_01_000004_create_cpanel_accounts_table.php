<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cpanel_accounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('whm_server_id')->constrained('whm_servers')->cascadeOnDelete();
            $table->foreignUlid('storage_repository_id')->nullable()->constrained('storage_repositories')->nullOnDelete();
            $table->string('username');
            $table->string('domain');
            $table->string('email')->nullable();
            $table->string('partition', 64)->default('home');
            $table->unsignedInteger('uid')->nullable();
            $table->unsignedInteger('gid')->nullable();
            $table->unsignedBigInteger('disk_used_mb')->default(0);
            $table->unsignedBigInteger('disk_limit_mb')->default(0);
            $table->boolean('is_suspended')->default(false);
            $table->boolean('is_excluded_by_size')->default(false)->index();
            $table->string('exclusion_reason')->nullable();
            $table->boolean('allow_oversize_override')->default(false);
            $table->text('oversize_override_reason')->nullable();
            $table->string('oversize_override_by')->nullable();
            $table->text('encrypted_repo_password')->nullable();
            $table->json('addon_domains')->nullable();
            $table->json('databases_meta')->nullable();
            $table->timestamp('last_backup_at')->nullable();
            $table->string('last_backup_status', 32)->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['whm_server_id', 'username']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cpanel_accounts');
    }
};
