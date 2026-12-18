<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cpanel_accounts', function (Blueprint $table) {
            $table->text('last_backup_error')->nullable()->after('last_backup_status');
            $table->timestamp('last_backup_attempt_at')->nullable()->after('last_backup_error');
        });
    }

    public function down(): void
    {
        Schema::table('cpanel_accounts', function (Blueprint $table) {
            $table->dropColumn(['last_backup_error', 'last_backup_attempt_at']);
        });
    }
};
