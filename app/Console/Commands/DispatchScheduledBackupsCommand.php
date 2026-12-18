<?php

namespace App\Console\Commands;

use App\Jobs\DispatchServerBackupsJob;
use App\Jobs\SyncWhmAccountsJob;
use App\Models\WhmServer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;

class DispatchScheduledBackupsCommand extends Command
{
    protected $signature = 'backup:dispatch-scheduled {--high : Dispatch on backups-high queue}';

    protected $description = 'Dispatch incremental Restic/Borg backups for all eligible cPanel accounts.';

    public function handle(): int
    {
        $high = (bool) $this->option('high');
        $servers = WhmServer::query()->where('status', 'active')->where('backups_enabled', true)->get();

        foreach ($servers as $server) {
            // Sync first so cPanel accounts created since the last run are backed up tonight too.
            Bus::chain([
                new SyncWhmAccountsJob($server->id),
                new DispatchServerBackupsJob($server->id, $high),
            ])->onQueue('maintenance')->dispatch();
            $this->info("Dispatched backup pipeline for {$server->name} ({$server->hostname}).");
        }

        return self::SUCCESS;
    }
}
