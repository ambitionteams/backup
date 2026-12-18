<?php

namespace App\Jobs;

use App\Models\StorageRepository;
use App\Services\Provisioning\ServerAutoProvisioner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProvisionBackupVaultJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly string $storageRepositoryId
    ) {
        $this->onQueue('maintenance');
    }

    public function handle(ServerAutoProvisioner $provisioner): void
    {
        $repo = StorageRepository::find($this->storageRepositoryId);
        if (! $repo) {
            return;
        }

        $provisioner->provisionBackupVault($repo);
    }
}
