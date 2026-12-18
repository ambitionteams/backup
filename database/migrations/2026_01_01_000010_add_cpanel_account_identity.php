<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A cPanel username can be reused after an account is terminated. These columns
 * pin each record to the real cPanel account (its UUID and creation time) and give
 * new accounts a repository folder that a later account with the same name can
 * never land in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cpanel_accounts', function (Blueprint $table): void {
            $table->string('cpanel_uuid', 64)->nullable()->after('username');
            $table->unsignedBigInteger('cpanel_created_at')->nullable()->after('cpanel_uuid');
            // Existing rows keep null, which means "folder named after the username" as before.
            $table->string('repo_dir')->nullable()->after('cpanel_created_at');
        });
    }

    public function down(): void
    {
        Schema::table('cpanel_accounts', function (Blueprint $table): void {
            $table->dropColumn(['cpanel_uuid', 'cpanel_created_at', 'repo_dir']);
        });
    }
};
