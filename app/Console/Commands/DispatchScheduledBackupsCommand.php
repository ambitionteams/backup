<?php

namespace App\Console\Commands;

use App\Jobs\DispatchServerBackupsJob;
use App\Models\WhmServer;
use Illuminate\Console\Command;

class DispatchScheduledBackupsCommand extends Command
{
    protected $signature = 'backup:dispatch-scheduled {--high : Dispatch on backups-high queue}';

    protected $description = 'Dispatch incremental Restic/Borg backups for all eligible cPanel accounts.';

    public function handle(): int
    {
        $high = (bool) $this->option('high');
        $servers = WhmServer::query()->where('status', 'active')->get();

        foreach ($servers as $server) {
            DispatchServerBackupsJob::dispatch($server->id, $high);
            $this->info("Dispatched backup pipeline for {$server->name} ({$server->hostname}).");
        }

        return self::SUCCESS;
    }
}
