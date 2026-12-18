<?php

namespace App\Jobs;

use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Services\Backup\BorgProcessRunner;
use App\Services\Backup\ResticProcessRunner;
use App\Services\Backup\SshRunner;
use App\Services\Domain\AccountFilterService;
use App\Services\Security\SecurityLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Redis;

class RunAccountBackupJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    // Large (>20 GB) accounts can take hours; must stay below the queue's retry_after.
    public int $timeout = 21600;

    public function __construct(
        public readonly string $cpanelAccountId,
        public readonly string $trigger = 'scheduled'
    ) {
        $this->onQueue($trigger === 'manual' ? 'backups-high' : 'backups-default');
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("account_backup:{$this->cpanelAccountId}"))->releaseAfter(120)->expireAfter(22000),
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

        $server = $account->whmServer;
        $repository = $account->storageRepository
            ?? StorageRepository::where('is_active', true)->orderByDesc('is_default')->first();

        if (! $repository) {
            return;
        }

        // 1. Pre-backup >20GB guard (FR-2.2)
        $eval = $filterService->enforceAndPersist($account, $server, 'pre_backup_guard');
        if (! $eval['eligible']) {
            return;
        }

        // 2. Per-server load throttling (FR-3.2)
        $load = $sshRunner->getLoadAverage($server);
        $server->update(['last_load_avg' => $load]);

        if ($load > $server->max_load_threshold) {
            $backoff = (int) config('backupserver.load_backoff_seconds', 180);
            $this->release($backoff);

            return;
        }

        // 3. Per-server Redis Funnel concurrency limit (max 2 concurrent backups per whm_server_id)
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
                    'error_message' => $e->getMessage(),
                ]);
                $account->update(['last_backup_status' => 'failed']);
                throw $e;
            }
        };

        if (config('queue.default') === 'redis') {
            Redis::funnel("backup_server_concurrency:{$server->id}")
                ->limit(max(1, $server->max_concurrent_backups))
                ->then($executeBackup, function (): void {
                    $this->release(60);
                });
        } else {
            $executeBackup();
        }
    }
}
