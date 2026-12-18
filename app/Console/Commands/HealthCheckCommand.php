<?php

namespace App\Console\Commands;

use App\Jobs\ServerHealthCheckJob;
use App\Models\WhmServer;
use Illuminate\Console\Command;

class HealthCheckCommand extends Command
{
    protected $signature = 'backup:health-check';

    protected $description = 'Run WHM API, SSH, Restic/Borg, and load average health checks across all servers.';

    public function handle(): int
    {
        $servers = WhmServer::all();
        foreach ($servers as $server) {
            ServerHealthCheckJob::dispatch($server->id);
        }

        $this->info("Dispatched health check for {$servers->count()} WHM server(s).");

        return self::SUCCESS;
    }
}
