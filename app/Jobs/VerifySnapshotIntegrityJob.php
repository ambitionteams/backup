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
        // Same queue/worker as backups and one server slot: heavy repo work never overlaps a backup.
        $this->onQueue('backups-default');
    }

    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 3700;

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(20);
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

        $ok = false;
        $ran = RunAccountBackupJob::withServerSlot($server, 'verify:'.$account->id, function () use (&$ok, $snapshot, $server, $account, $repository, $resticRunner, $borgRunner) {
            $ok = $snapshot->engine === 'borg'
                ? $borgRunner->checkIntegrity($server, $account, $repository)
                : $resticRunner->checkIntegrity($server, $account, $repository);
        });
        if (! $ran) {
            $this->release(300);

            return;
        }

        $snapshot->update([
            'status' => $ok ? 'verified' : 'failed',
            'checksum_verified_at' => $ok ? now() : null,
        ]);
    }
}
