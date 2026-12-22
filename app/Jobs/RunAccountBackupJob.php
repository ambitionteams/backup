<?php

namespace App\Jobs;

use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Models\WhmServer;
use App\Services\Backup\BorgProcessRunner;
use App\Services\Backup\ResticProcessRunner;
use App\Services\Backup\SshRunner;
use App\Services\Domain\AccountFilterService;
use App\Services\Security\SecurityLogger;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

class RunAccountBackupJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const DESTINATION_DELETED = 'Not backed up: the backup destination was deleted. Choose a new one in the Backup Job of this server.';

    // Waiting for a lower server load is not a failure: retry freely until retryUntil(),
    // but give up after 3 real errors.
    public int $tries = 0;

    public int $maxExceptions = 3;

    /** One queued/running backup per account at a time (repeated Start clicks are ignored). */
    public int $uniqueFor = 43200;

    // Large (>20 GB) accounts can take hours; must stay below the queue's retry_after.
    public int $timeout = 43000;

    public function __construct(
        public readonly string $cpanelAccountId,
        public readonly string $trigger = 'scheduled'
    ) {
        $this->onQueue($trigger === 'manual' ? 'backups-high' : 'backups-default');
    }

    public function uniqueId(): string
    {
        return $this->cpanelAccountId;
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(20);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [300, 900];
    }

    /**
     * Called once the job has finally failed (3 errors, timeout or out of retry time).
     */
    public function failed(?\Throwable $e): void
    {
        CpanelAccount::whereKey($this->cpanelAccountId)->update([
            'last_backup_status' => 'failed',
            'last_backup_error' => self::errorText($e?->getMessage() ?: 'Backup job failed.'),
            'last_backup_attempt_at' => now(),
        ]);
    }

    public static function errorText(string $message): string
    {
        $lines = preg_split('/\R/', $message) ?: [];
        // Drop SSH login banners / decorations (lines of only *, =, -, # ...) and blank lines.
        $lines = array_values(array_filter(
            array_map('rtrim', $lines),
            fn (string $l): bool => trim($l) !== '' && ! preg_match('/^[\s*=#_\-~.]+$/', $l)
        ));
        // Remove inline runs of decoration characters left over on the first line.
        $text = preg_replace('/[*=#]{5,}/', '', implode("\n", $lines)) ?? '';
        $text = trim($text);

        // The real error is at the end of restic's output: keep the tail.
        return mb_strlen($text) > 2000 ? '…'.mb_substr($text, -2000) : $text;
    }

    /** Short one-line reason for lists: the last meaningful line. */
    public static function errorSummary(?string $error): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $error) ?: [])));

        return (string) end($lines);
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("account_backup:{$this->cpanelAccountId}"))->releaseAfter(120)->expireAfter(44000),
        ];
    }

    public function handle(
        AccountFilterService $filterService,
        SshRunner $sshRunner,
        ResticProcessRunner $resticRunner,
        BorgProcessRunner $borgRunner,
        SecurityLogger $securityLogger
    ): void {
        $account = CpanelAccount::with(['whmServer', 'storageRepository'])->find($this->cpanelAccountId);
        if (! $account || ! $account->whmServer) {
            return;
        }

        // Its destination was deleted: never fall back to a different one on our own.
        if ($account->storage_repository_id && ! $account->storageRepository) {
            $account->update(['last_backup_status' => 'skipped', 'last_backup_error' => self::DESTINATION_DELETED]);

            return;
        }

        $server = $account->whmServer;
        $repository = $account->storageRepository
            ?? StorageRepository::where('is_active', true)->orderByDesc('is_default')->first();

        if (! $repository) {
            return;
        }

        // 1. Pre-backup >20GB guard (FR-2.2)
        $eval = $filterService->enforceAndPersist($account, $server, 'pre_backup_guard');
        if (! $eval['eligible']) {
            $account->update([
                'last_backup_status' => 'skipped',
                'last_backup_error' => 'Not backed up: '.($eval['reason'] ?? 'not eligible'),
            ]);

            return;
        }

        // 2. Per-server concurrency limit: at most max_concurrent_backups at once, whatever
        // the queue driver or however many workers are alive (CloudLinux limits per user).
        $slot = self::acquireServerSlot($server->id, (int) $server->max_concurrent_backups, $account->id);
        if (! $slot) {
            $this->release(120);

            return;
        }

        // Heartbeat: proves this worker is alive. backup:recover-stale requeues a backup whose
        // worker was killed (it would otherwise sit "running" until the 12h queue timeout).
        self::beat($account->id);
        SshRunner::$heartbeat = function () use ($account, $server, $repository): void {
            self::beat($account->id);
            // Deleted in the panel while this backup runs: throwing closes the SSH session.
            if (! WhmServer::whereKey($server->id)->exists() || ! StorageRepository::whereKey($repository->id)->exists()) {
                throw new \RuntimeException('Backup stopped: the server or destination was deleted.');
            }
        };

        try {
            $this->runWithSlot($account, $server, $repository, $sshRunner, $resticRunner, $borgRunner, $securityLogger);
        } finally {
            SshRunner::$heartbeat = null;
            Cache::forget(self::heartbeatKey($account->id));
            $slot->release();
        }
    }

    /** Take one of the server's backup slots, or null when all are busy. */
    public static function acquireServerSlot(string $serverId, int $max, ?string $ownerAccountId = null): ?Lock
    {
        for ($i = 0; $i < max(1, $max); $i++) {
            $lock = Cache::lock(self::slotKey($serverId, $i), 44000);
            if ($lock->get()) {
                Cache::put(self::slotKey($serverId, $i).":owner", (string) $ownerAccountId, 44000);

                return $lock;
            }
        }

        return null;
    }

    /**
     * Run other heavy repo work (prune, integrity check) in a backup slot of the server, with
     * the same heartbeat, so it never runs alongside a backup. False when all slots are busy.
     */
    public static function withServerSlot(WhmServer $server, string $owner, callable $work): bool
    {
        $slot = self::acquireServerSlot($server->id, (int) $server->max_concurrent_backups, $owner);
        if (! $slot) {
            return false;
        }
        self::beat($owner);
        SshRunner::$heartbeat = fn () => self::beat($owner);
        try {
            $work();
        } finally {
            SshRunner::$heartbeat = null;
            Cache::forget(self::heartbeatKey($owner));
            $slot->release();
        }

        return true;
    }

    public static function slotKey(string $serverId, int $i): string
    {
        return "backup_server_slot:{$serverId}:{$i}";
    }

    public static function heartbeatKey(string $accountId): string
    {
        return "backup_heartbeat:{$accountId}";
    }

    public static function beat(string $accountId): void
    {
        Cache::put(self::heartbeatKey($accountId), time(), 600);
    }

    public static function overlapLockKey(string $accountId): string
    {
        return (new WithoutOverlapping("account_backup:{$accountId}"))->getLockKey(new self($accountId));
    }

    private function runWithSlot(
        CpanelAccount $account,
        WhmServer $server,
        StorageRepository $repository,
        SshRunner $sshRunner,
        ResticProcessRunner $resticRunner,
        BorgProcessRunner $borgRunner,
        SecurityLogger $securityLogger
    ): void {
        // 3. Per-server load throttling (FR-3.2)
        try {
            $load = $sshRunner->getLoadAverage($server);
        } catch (\App\Services\Backup\SshTimeoutException $e) {
            // Server too busy to even answer: that is "wait", not "fail".
            $backoff = (int) config('backupserver.load_backoff_seconds', 180);
            $account->update([
                'last_backup_status' => 'waiting',
                'last_backup_error' => "{$server->hostname} is busy (slow to answer); retrying in ".intdiv($backoff, 60).' min.',
            ]);
            $this->release($backoff);

            return;
        } catch (\Throwable $e) {
            $account->update([
                'last_backup_status' => 'failed',
                'last_backup_error' => self::errorText("Could not connect to {$server->hostname}: ".$e->getMessage()),
                'last_backup_attempt_at' => now(),
            ]);
            throw $e;
        }
        $server->update(['last_load_avg' => $load]);

        if ($load > $server->max_load_threshold) {
            $backoff = (int) config('backupserver.load_backoff_seconds', 180);
            $account->update([
                'last_backup_status' => 'waiting',
                'last_backup_error' => "Server load {$load} is above the limit {$server->max_load_threshold}; retrying in ".intdiv($backoff, 60).' min.',
            ]);
            $this->release($backoff);

            return;
        }

        $account->update([
            'last_backup_status' => 'running',
            'last_backup_error' => null,
            'last_backup_attempt_at' => now(),
        ]);

        $executeBackup = function () use ($account, $server, $repository, $resticRunner, $borgRunner, $securityLogger): void {
            $engine = $server->backup_engine === 'borg' ? 'borg' : 'restic';

            $snapshot = BackupSnapshot::create([
                'cpanel_account_id' => $account->id,
                'storage_repository_id' => $repository->id,
                'engine' => $engine,
                'restic_snapshot_id' => str_repeat('0', 64),
                'short_id' => 'pending',
                'status' => 'running',
                'domain_manifest' => $account->addon_domains ?? [],
                'database_manifest' => $account->databases_meta ?? [],
                'tags' => ["server:{$server->hostname}", "user:{$account->username}", "trigger:{$this->trigger}"],
                'snapshot_time' => now(),
            ]);

            try {
                $summary = $engine === 'borg'
                    ? $borgRunner->backup($server, $account, $repository)
                    : $resticRunner->backup($server, $account, $repository, ["trigger:{$this->trigger}"]);

                $verified = $engine === 'borg'
                    ? $borgRunner->checkIntegrity($server, $account, $repository)
                    : $resticRunner->checkIntegrity($server, $account, $repository);

                $snapshot->update([
                    'restic_snapshot_id' => $summary['snapshot_id'],
                    'short_id' => $summary['short_id'],
                    'size_bytes' => $summary['size_bytes'],
                    'files_new' => $summary['files_new'],
                    'files_changed' => $summary['files_changed'],
                    'duration_seconds' => $summary['duration_seconds'],
                    'status' => $verified ? 'verified' : 'failed',
                    'checksum_verified_at' => $verified ? now() : null,
                ]);

                $account->update([
                    'last_backup_at' => now(),
                    'last_backup_status' => $verified ? 'verified' : 'failed',
                    'last_backup_error' => $verified ? null : 'Backup was saved but the integrity check (restic check) failed.',
                ]);

                $securityLogger->log(
                    action: 'backup.completed',
                    actorType: 'system',
                    actorId: 'RunAccountBackupJob',
                    severity: 'info',
                    metadata: [
                        'cpanel_account_id' => $account->id,
                        'snapshot_id' => $snapshot->id,
                        'engine' => $engine,
                        'verified' => $verified,
                    ]
                );
            } catch (\Throwable $e) {
                $snapshot->update([
                    'status' => 'failed',
                    'error_message' => self::errorText($e->getMessage()),
                ]);
                $account->update([
                    'last_backup_status' => 'failed',
                    'last_backup_error' => self::errorText($e->getMessage()),
                ]);
                throw $e;
            }
        };

        $executeBackup();
    }
}
