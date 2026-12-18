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
        $this->onQueue('maintenance');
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

        $result = $server->backup_engine === 'borg'
            ? $borgRunner->pruneRetention($server, $account, $repository)
            : $resticRunner->pruneRetention($server, $account, $repository);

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
