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
        // Only an admin-set "maintenance" status pauses backups. An "unreachable" health probe
        // must not silently skip the night: each backup reports its own connection error instead.
        if (! $server || $server->status === 'maintenance' || ! $server->backups_enabled) {
            return;
        }

        $accounts = $server->cpanelAccounts()->whereNull('deleted_at')->get();
        $queue = $this->highPriority ? 'backups-high' : 'backups-default';

        foreach ($accounts as $account) {
            $eval = $filterService->enforceAndPersist($account, $server, 'scheduler');
            if (! $eval['eligible']) {
                continue;
            }

            // A backup that is really still running keeps its status; a stale one (worker killed) is re-queued.
            $stillRunning = $account->last_backup_status === 'running'
                && $account->last_backup_attempt_at?->gt(now()->subHours(12));
            if (! $stillRunning) {
                $account->update(['last_backup_status' => 'queued', 'last_backup_error' => null]);
            }

            RunAccountBackupJob::dispatch($account->id, $this->highPriority ? 'manual' : 'scheduled')
                ->onQueue($queue);
        }
    }
}
