<?php

namespace App\Jobs;

use App\Models\BackupSnapshot;
use App\Services\Backup\BorgProcessRunner;
use App\Services\Backup\ResticProcessRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class VerifySnapshotIntegrityJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $backupSnapshotId
    ) {
        $this->onQueue('maintenance');
    }

    public function handle(ResticProcessRunner $resticRunner, BorgProcessRunner $borgRunner): void
    {
        $snapshot = BackupSnapshot::with(['cpanelAccount.whmServer', 'storageRepository'])->find($this->backupSnapshotId);
        if (! $snapshot || ! $snapshot->cpanelAccount || ! $snapshot->cpanelAccount->whmServer || ! $snapshot->storageRepository) {
            return;
        }

        $account = $snapshot->cpanelAccount;
        $server = $account->whmServer;
        $repository = $snapshot->storageRepository;

        $ok = $snapshot->engine === 'borg'
            ? $borgRunner->checkIntegrity($server, $account, $repository)
            : $resticRunner->checkIntegrity($server, $account, $repository);

        $snapshot->update([
            'status' => $ok ? 'verified' : 'failed',
            'checksum_verified_at' => $ok ? now() : null,
        ]);
    }
}
