<?php

namespace App\Jobs;

use App\Models\WhmServer;
use App\Services\Backup\SshRunner;
use App\Services\Backup\SshTimeoutException;
use App\Services\Whm\WhmApiClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class ServerHealthCheckJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly string $whmServerId
    ) {
        $this->onQueue('maintenance');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping("health:{$this->whmServerId}"))->dontRelease()->expireAfter(300)];
    }

    public function handle(WhmApiClient $whmApiClient, SshRunner $sshRunner): void
    {
        $server = WhmServer::find($this->whmServerId);
        if (! $server) {
            return;
        }

        try {
            $whmApiClient->verifyVersion($server);
            $loadAvg = $sshRunner->getLoadAverage($server);
            $binaries = $sshRunner->checkBackupBinaries($server);

            $server->update([
                'status' => $server->status === 'maintenance' ? 'maintenance' : 'active',
                'last_load_avg' => $loadAvg,
                'restic_version' => $binaries['restic'],
                'borg_version' => $binaries['borg'],
                'last_health_error' => null,
                'last_health_check_at' => now(),
            ]);
        } catch (SshTimeoutException $e) {
            // Busy, not down (SSH connected; a dead host fails within ConnectTimeout=10s).
            $server->update([
                'status' => $server->status === 'maintenance' ? 'maintenance' : 'active',
                'last_health_error' => $e->getMessage(),
                'last_health_check_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $server->update([
                'status' => 'unreachable',
                'last_health_error' => $e->getMessage(),
                'last_health_check_at' => now(),
            ]);
        }
    }
}
