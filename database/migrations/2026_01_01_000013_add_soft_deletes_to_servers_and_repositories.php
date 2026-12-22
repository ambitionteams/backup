<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Servers and destinations are removed from the panel with a soft delete: a hard
 * delete would cascade to the accounts and snapshots, losing the only copy of the
 * encryption passwords needed to open the backup files.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whm_servers', fn (Blueprint $table) => $table->softDeletes());
        Schema::table('storage_repositories', fn (Blueprint $table) => $table->softDeletes());
    }

    public function down(): void
    {
        Schema::table('whm_servers', fn (Blueprint $table) => $table->dropSoftDeletes());
        Schema::table('storage_repositories', fn (Blueprint $table) => $table->dropSoftDeletes());
    }
};
