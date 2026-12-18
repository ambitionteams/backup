<?php

namespace App\Console\Commands;

use App\Jobs\SyncWhmAccountsJob;
use App\Models\WhmServer;
use Illuminate\Console\Command;

class SyncAccountsCommand extends Command
{
    protected $signature = 'backup:sync-accounts {--server= : Specific WHM server ID or hostname}';

    protected $description = 'Synchronize cPanel accounts from active WHM servers and enforce >20GB size rules.';

    public function handle(): int
    {
        $query = WhmServer::query()->where('status', '!=', 'maintenance');

        if ($serverFilter = $this->option('server')) {
            $query->where(function ($q) use ($serverFilter): void {
                $q->where('id', $serverFilter)->orWhere('hostname', $serverFilter);
            });
        }

        $servers = $query->get();
        foreach ($servers as $server) {
            SyncWhmAccountsJob::dispatch($server->id);
            $this->info("Dispatched account sync for {$server->name} ({$server->hostname}).");
        }

        return self::SUCCESS;
    }
}
