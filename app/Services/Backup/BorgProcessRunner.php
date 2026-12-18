<?php

namespace App\Services\Backup;

use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Models\WhmServer;
use RuntimeException;

class BorgProcessRunner
{
    public function __construct(
        private readonly SshRunner $sshRunner
    ) {}

    /**
     * Build ephemeral BorgBackup environment variables (SEC-1.2).
     *
     * @return array<string, string>
     */
    public function buildEnv(CpanelAccount $account, StorageRepository $repository): array
    {
        $repoUri = $repository->accountRepositoryUri($account, 'borg');
        $passphrase = $account->encrypted_repo_password ?: $repository->encrypted_restic_password;

        return [
            'BORG_REPO' => $repoUri,
            'BORG_PASSPHRASE' => $passphrase,
            'BORG_RELOCATED_REPO_ACCESS_IS_OK' => 'no',
            'BORG_UNKNOWN_UNENCRYPTED_REPO_ACCESS_IS_OK' => 'no',
        ];
    }

    /**
     * Execute incremental BorgBackup snapshot with repokey-blake2 encryption & zstd,3 compression (FR-4.1b).
     */
    public function backup(WhmServer $server, CpanelAccount $account, StorageRepository $repository): array
    {
        $username = $this->sshRunner->assertValidUsername($account->username);
        $this->sshRunner->verifyHomeOwnership($server, $account);

        $env = $this->buildEnv($account, $repository);
        $archiveName = sprintf('%s-%s', $username, now()->format('Ymd-His'));
        $home = $account->homeDirectory();

        $preDb = $this->sshRunner->buildPreBackupDbStagingCommand($account);
        $cleanup = $this->sshRunner->buildCleanupDbStagingCommand($account);

        $borgCmd = sprintf(
            'borg info >/dev/null 2>&1 || borg init --encryption=repokey-blake2; nice -n 19 ionice -c 3 borg create --json --compression zstd,3 ::%s %s',
            escapeshellarg($archiveName),
            escapeshellarg($home)
        );

        $started = microtime(true);
        $fullCommand = "({$preDb}) && ({$borgCmd}); EXIT_CODE=\$?; {$cleanup}; exit \$EXIT_CODE";

        $result = $this->sshRunner->run($server, $fullCommand, $env, 21000);
        $duration = max(1, (int) round(microtime(true) - $started));

        if ($result['exit_code'] !== 0) {
            throw new RuntimeException("BorgBackup failed for {$username}@{$server->hostname}: {$result['stderr']}");
        }

        $decoded = json_decode($result['stdout'], true);
        if (! is_array($decoded) || empty($decoded['archive']['id'])) {
            throw new RuntimeException('BorgBackup did not emit valid JSON archive metadata.');
        }

        $archiveId = (string) $decoded['archive']['id'];
        $stats = $decoded['archive']['stats'] ?? [];

        return [
            'snapshot_id' => $archiveId,
            'short_id' => substr($archiveId, 0, 8),
            'size_bytes' => (int) ($stats['original_size'] ?? 0),
            'files_new' => (int) ($stats['nfiles'] ?? 0),
            'files_changed' => 0,
            'duration_seconds' => $duration,
            'raw' => $decoded,
        ];
    }

    public function checkIntegrity(WhmServer $server, CpanelAccount $account, StorageRepository $repository): bool
    {
        $env = $this->buildEnv($account, $repository);
        $result = $this->sshRunner->run($server, 'nice -n 19 ionice -c 3 borg check --verify-data', $env, 900);

        return $result['exit_code'] === 0;
    }

    public function pruneRetention(WhmServer $server, CpanelAccount $account, StorageRepository $repository): array
    {
        $keepDays = $repository->keepWithinDays();
        $minVerified = (int) config('backupserver.minimum_verified_snapshots', 1);

        $recentVerifiedCount = BackupSnapshot::query()
            ->where('cpanel_account_id', $account->id)
            ->where('storage_repository_id', $repository->id)
            ->where('status', 'verified')
            ->where('snapshot_time', '>=', now()->subDays($keepDays))
            ->count();

        if ($recentVerifiedCount < $minVerified) {
            return [
                'aborted' => true,
                'reason' => "Safety guard triggered: only {$recentVerifiedCount} verified Borg snapshot(s) exist in the past {$keepDays} days.",
            ];
        }

        $env = $this->buildEnv($account, $repository);
        $cmd = sprintf(
            'nice -n 19 ionice -c 3 borg prune --keep-within=%dd --save-space && nice -n 19 ionice -c 3 borg compact',
            $keepDays
        );

        $result = $this->sshRunner->run($server, $cmd, $env, 1800);
        if ($result['exit_code'] !== 0) {
            throw new RuntimeException("Borg prune failed for {$account->username}: {$result['stderr']}");
        }

        return [
            'aborted' => false,
            'output' => $result['stdout'],
        ];
    }
}
