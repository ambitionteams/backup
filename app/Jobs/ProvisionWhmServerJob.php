<?php

namespace App\Jobs;

use App\Models\WhmServer;
use App\Services\Provisioning\ServerAutoProvisioner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProvisionWhmServerJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly string $whmServerId
    ) {
        $this->onQueue('maintenance');
    }

    public function handle(ServerAutoProvisioner $provisioner): void
    {
        $server = WhmServer::find($this->whmServerId);
        if (! $server) {
            return;
        }

        $provisioner->provisionWhmServer($server);
        SyncWhmAccountsJob::dispatch($server->id);
    }
}
