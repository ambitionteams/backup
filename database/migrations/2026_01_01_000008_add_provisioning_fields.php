<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whm_servers', function (Blueprint $table) {
            $table->string('whm_url')->nullable()->after('hostname');
            $table->text('encrypted_root_password')->nullable()->after('encrypted_whm_token');
            $table->string('provisioning_status', 32)->default('ready')->after('status');
            $table->text('provisioning_log')->nullable()->after('last_health_error');
            $table->text('encrypted_whm_token')->nullable()->change();
            $table->text('encrypted_ssh_private_key')->nullable()->change();
        });

        Schema::table('storage_repositories', function (Blueprint $table) {
            $table->text('encrypted_ssh_password')->nullable()->after('encrypted_ssh_private_key');
            $table->string('provisioning_status', 32)->default('ready')->after('is_active');
            $table->text('provisioning_log')->nullable()->after('provisioning_status');
        });
    }

    public function down(): void
    {
        Schema::table('whm_servers', function (Blueprint $table) {
            $table->dropColumn(['whm_url', 'encrypted_root_password', 'provisioning_status', 'provisioning_log']);
        });

        Schema::table('storage_repositories', function (Blueprint $table) {
            $table->dropColumn(['encrypted_ssh_password', 'provisioning_status', 'provisioning_log']);
        });
    }
};
