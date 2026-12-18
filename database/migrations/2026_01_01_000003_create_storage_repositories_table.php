<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_repositories', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('driver', 32); // s3, b2, wasabi, minio, local_ssh
            $table->string('bucket');
            $table->string('endpoint')->nullable();
            $table->string('region', 64)->default('us-east-1');
            $table->string('base_path')->default('cpanel-backup-dashboard');
            $table->string('ssh_host')->nullable();
            $table->unsignedInteger('ssh_port')->default(22);
            $table->string('ssh_username')->default('backup-runner');
            $table->text('encrypted_ssh_private_key')->nullable();
            $table->text('encrypted_access_key')->nullable();
            $table->text('encrypted_secret_key')->nullable();
            $table->text('encrypted_restic_password');
            $table->json('retention_policy');
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_repositories');
    }
};
