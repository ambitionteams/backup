<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin panel IP whitelist managed from the dashboard (in addition to ADMIN_ALLOWED_CIDRS in .env).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_allowed_ips', function (Blueprint $table): void {
            $table->id();
            $table->string('cidr', 64)->unique();
            $table->string('label', 100)->nullable();
            $table->string('added_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_allowed_ips');
    }
};
