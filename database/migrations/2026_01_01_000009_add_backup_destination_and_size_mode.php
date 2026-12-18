<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whm_servers', function (Blueprint $table) {
            // Destination chosen for this WHM server (JetBackup-style "backup job")
            $table->foreignUlid('storage_repository_id')->nullable()->after('isolated_repo_prefix')
                ->constrained('storage_repositories')->nullOnDelete();
            $table->boolean('backups_enabled')->default(false)->after('storage_repository_id');
            // 'min' = only accounts larger than account_size_limit_mb
            // 'max' = only accounts up to account_size_limit_mb (SRS v1.1 FR-2)
            // 'all' = every account
            $table->string('size_filter_mode', 8)->default('max')->after('enforce_size_limit');
            $table->text('encrypted_sso_secret')->nullable()->after('encrypted_root_password');
            $table->boolean('cpanel_plugin_installed')->default(false)->after('provisioning_log');
        });

        // Servers that existed before this change keep running backups as they did.
        DB::table('whm_servers')->update(['backups_enabled' => true]);
    }

    public function down(): void
    {
        Schema::table('whm_servers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('storage_repository_id');
            $table->dropColumn(['backups_enabled', 'size_filter_mode', 'encrypted_sso_secret', 'cpanel_plugin_installed']);
        });
    }
};
