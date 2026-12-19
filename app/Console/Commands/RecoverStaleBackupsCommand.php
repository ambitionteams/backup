<?php

namespace App\Console\Commands;

use App\Jobs\RunAccountBackupJob;
use App\Models\CpanelAccount;
use App\Models\WhmServer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A backup worker can be killed (host limits, OOM, deploy). Its job then stays "reserved"
 * and the account "running" until the 12h queue timeout, and its server slot stays taken.
 * Running backups refresh a heartbeat every minute; anything "running" without one is
 * dead: free its slot and locks and put the job back in the queue.
 */
class RecoverStaleBackupsCommand extends Command
{
    protected $signature = 'backup:recover-stale';

    protected $description = 'Requeue backups whose worker died (no heartbeat for 10 minutes)';

    public function handle(): int
    {
        $jobsTable = config('queue.connections.database.table', 'jobs');
        $stale = CpanelAccount::where('last_backup_status', 'running')
            ->where('last_backup_attempt_at', '<', now()->subMinutes(10))
            ->get()
            ->reject(fn (CpanelAccount $a) => Cache::has(RunAccountBackupJob::heartbeatKey($a->id)));

        foreach ($stale as $account) {
            Cache::lock(RunAccountBackupJob::overlapLockKey($account->id))->forceRelease();

            $requeued = config('queue.default') === 'database'
                ? DB::table($jobsTable)->whereNotNull('reserved_at')
                    ->where('payload', 'like', '%'.$account->id.'%')
                    ->update(['reserved_at' => null, 'available_at' => now()->timestamp])
                : 0;

            $account->update([
                'last_backup_status' => $requeued ? 'queued' : 'failed',
                'last_backup_error' => $requeued
                    ? 'The previous attempt stopped unexpectedly (worker was killed); queued again.'
                    : 'The backup stopped unexpectedly (worker was killed); it will run again at the next nightly backup.',
            ]);
            $this->line("{$account->username}: ".($requeued ? 'requeued' : 'marked failed'));
        }

        // Free server slots whose holder is gone (no heartbeat), including ones from before
        // slots recorded their owner.
        foreach (WhmServer::all() as $server) {
            for ($i = 0; $i < max(1, (int) $server->max_concurrent_backups); $i++) {
                $key = RunAccountBackupJob::slotKey($server->id, $i);
                $owner = (string) Cache::get("{$key}:owner", '');
                if ($owner !== '' && Cache::has(RunAccountBackupJob::heartbeatKey($owner))) {
                    continue;
                }
                Cache::lock($key)->forceRelease();
                Cache::forget("{$key}:owner");
            }
        }

        return self::SUCCESS;
    }
}
