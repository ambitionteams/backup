<?php

namespace App\Jobs;

use App\Models\WhmServer;
use App\Services\Domain\AccountFilterService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DispatchServerBackupsJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $whmServerId,
        public readonly bool $highPriority = false
    ) {
        $this->onQueue('maintenance');
    }

    public function handle(AccountFilterService $filterService): void
    {
        $server = WhmServer::find($this->whmServerId);
        if (! $server || $server->status !== 'active' || ! $server->backups_enabled) {
            return;
        }

        $accounts = $server->cpanelAccounts()->whereNull('deleted_at')->get();
        $queue = $this->highPriority ? 'backups-high' : 'backups-default';

        foreach ($accounts as $account) {
            $eval = $filterService->enforceAndPersist($account, $server, 'scheduler');
            if (! $eval['eligible']) {
                continue;
            }

            RunAccountBackupJob::dispatch($account->id, $this->highPriority ? 'manual' : 'scheduled')
                ->onQueue($queue);
        }
    }
}
