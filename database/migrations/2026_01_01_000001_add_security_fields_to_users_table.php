<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 32)->default('super_admin')->after('password');
            $table->json('allowed_ips')->nullable()->after('role');
            $table->boolean('is_active')->default(true)->after('allowed_ips');
            $table->timestamp('last_login_at')->nullable()->after('is_active');
            $table->ipAddress('last_login_ip')->nullable()->after('last_login_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['role', 'allowed_ips', 'is_active', 'last_login_at', 'last_login_ip']);
        });
    }
};
