<?php

namespace App\Jobs;

use App\Models\CpanelAccount;
use App\Services\Backup\BorgProcessRunner;
use App\Services\Backup\ResticProcessRunner;
use App\Services\Security\SecurityLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PruneRetentionJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $cpanelAccountId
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

    public function handle(
        ResticProcessRunner $resticRunner,
        BorgProcessRunner $borgRunner,
        SecurityLogger $securityLogger
    ): void {
        $account = CpanelAccount::with(['whmServer', 'storageRepository'])->find($this->cpanelAccountId);
        if (! $account || ! $account->whmServer || ! $account->storageRepository) {
            return;
        }

        $server = $account->whmServer;
        $repository = $account->storageRepository;

        $result = null;
        $ran = RunAccountBackupJob::withServerSlot($server, 'prune:'.$account->id, function () use (&$result, $server, $account, $repository, $resticRunner, $borgRunner) {
            $result = $server->backup_engine === 'borg'
                ? $borgRunner->pruneRetention($server, $account, $repository)
                : $resticRunner->pruneRetention($server, $account, $repository);
        });
        if (! $ran) {
            $this->release(300);

            return;
        }

        $securityLogger->log(
            action: $result['aborted'] ? 'backup.prune_aborted_safety_guard' : 'backup.prune_completed',
            actorType: 'system',
            actorId: 'PruneRetentionJob',
            severity: $result['aborted'] ? 'warning' : 'info',
            metadata: [
                'cpanel_account_id' => $account->id,
                'reason' => $result['reason'] ?? null,
            ]
        );
    }
}
