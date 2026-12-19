<?php

namespace App\Services\Backup;

use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Models\WhmServer;
use RuntimeException;
use Symfony\Component\Process\Process;

class ResticProcessRunner
{
    public function __construct(
        private readonly SshRunner $sshRunner
    ) {}

    /**
     * Build ephemeral secret environment variables (SEC-1.2).
     * Credentials NEVER appear in CLI flags or /proc/<pid>/cmdline.
     *
     * @return array<string, string>
     */
    public function buildEnv(CpanelAccount $account, StorageRepository $repository): array
    {
        $repoUri = $repository->accountRepositoryUri($account, 'restic');
        $password = $account->encrypted_repo_password ?: $repository->encrypted_restic_password;

        $env = [
            'RESTIC_REPOSITORY' => $repoUri,
            'RESTIC_PASSWORD' => $password,
            'RESTIC_CACHE_DIR' => '/tmp/restic-cache-'.$account->username,
        ];

        if ($repository->driver !== 'local_ssh') {
            $env['AWS_ACCESS_KEY_ID'] = (string) $repository->encrypted_access_key;
            $env['AWS_SECRET_ACCESS_KEY'] = (string) $repository->encrypted_secret_key;
            $env['AWS_DEFAULT_REGION'] = $repository->region ?: 'us-east-1';
        }

        return $env;
    }

    /**
     * Execute incremental Restic backup wrapped in nice -n 19 ionice -c 3 (FR-4.1, SEC-0.3).
     *
     * @return array{snapshot_id: string, short_id: string, size_bytes: int, files_new: int, files_changed: int, duration_seconds: int, raw: array}
     */
    public function backup(WhmServer $server, CpanelAccount $account, StorageRepository $repository, array $extraTags = []): array
    {
        $username = $this->sshRunner->assertValidUsername($account->username);
        $this->sshRunner->verifyHomeOwnership($server, $account);

        $env = $this->buildEnv($account, $repository);
        $home = $account->homeDirectory();

        $tags = array_merge([
            "server:{$server->hostname}",
            "user:{$username}",
            "domain:{$account->domain}",
        ], $extraTags);

        $tagFlags = implode(' ', array_map(fn (string $t): string => '--tag '.escapeshellarg($t), $tags));

        // Ensure repository is initialized idempotently, stage DBs atomically, run restic with idle I/O, and cleanup staging.
        $preDb = $this->sshRunner->buildPreBackupDbStagingCommand($account);
        $cleanup = $this->sshRunner->buildCleanupDbStagingCommand($account);

        $resticCmd = 'restic snapshots --json >/dev/null 2>&1 || restic init --json >/dev/null; '.self::politeHeavyCommand(
            // --retry-lock: wait for a nightly prune/check on this repo instead of failing.
            sprintf('restic backup %s %s --exclude-caches --retry-lock 1h --json', escapeshellarg($home), $tagFlags),
            $home
        );

        $started = microtime(true);
        $fullCommand = "({$preDb}) && ({$resticCmd}); EXIT_CODE=\$?; {$cleanup}; exit \$EXIT_CODE";

        $result = $this->sshRunner->run($server, $fullCommand, $env, 42000);
        $duration = max(1, (int) round(microtime(true) - $started));

        // Exit 3 = snapshot saved, but a few files (e.g. deleted mid-backup) could not be read.
        $partial = $result['exit_code'] === 3 && str_contains($result['stdout'], '"summary"');
        if ($result['exit_code'] !== 0 && ! $partial) {
            throw new RuntimeException("Restic backup failed for {$username}@{$server->hostname}: {$result['stderr']}");
        }

        $summary = $this->parseNdjsonSummary($result['stdout']);
        $summary['duration_seconds'] = $duration;

        return $summary;
    }

    /**
     * Wrap a disk-heavy command so it runs at idle priority with our own read cap.
     *
     * On CloudLinux the SSH login of backup-runner is placed in an LVE (often 10 MB/s
     * disk, 1 core), which made first backups of 100+ GB accounts take many hours.
     * When systemd is available the command is started by systemd (as a transient
     * unit, outside that LVE) with Nice=19, idle I/O class, a CPU quota and a disk read
     * cap (config backupserver.backup_io_read_limit), so client sites keep priority.
     * Without systemd it falls back to plain nice/ionice. Nothing on the server is
     * reconfigured and no service is restarted.
     */
    public static function politeHeavyCommand(string $command, string $ioPath): string
    {
        $limit = (string) config('backupserver.backup_io_read_limit', '60M');
        $cpu = (string) config('backupserver.backup_cpu_quota', '400');

        $vars = sprintf(
            'BG_CMD=%s; BG_IOPATH=%s; BG_LIMIT=%s; BG_CPU=%s; ',
            escapeshellarg($command),
            escapeshellarg($ioPath),
            escapeshellarg($limit),
            escapeshellarg($cpu)
        );

        return $vars.<<<'SH'
bg_polite() {
  if [ "$(id -u)" = 0 ] && [ -d /run/systemd/system ] && systemd-run --help 2>/dev/null | grep -q -- '--pipe'; then
    bg_props=(-p Nice=19 -p IOSchedulingClass=idle -p CPUSchedulingPolicy=batch -p "CPUQuota=${BG_CPU}%" -p RuntimeMaxSec=43000)
    if [ -n "$BG_LIMIT" ] && systemd-run --quiet --wait --collect -p "IOReadBandwidthMax=$BG_IOPATH $BG_LIMIT" /bin/true >/dev/null 2>&1; then
      bg_props+=(-p "IOReadBandwidthMax=$BG_IOPATH $BG_LIMIT")
    fi
    bg_job=$(mktemp /root/.backupguard-job.XXXXXX) || return 1
    { echo 'rm -f -- "$0"'; export -p | grep -E '^declare -x (RESTIC|AWS|BORG)_'; printf 'export PATH=%q HOME=/root\n' "$PATH"; printf '%s\n' "$BG_CMD"; } > "$bg_job"
    systemd-run --quiet --wait --pipe --collect "${bg_props[@]}" /bin/bash "$bg_job"; bg_rc=$?
    rm -f -- "$bg_job"
    return $bg_rc
  fi
  nice -n 19 ionice -c 3 /bin/bash -c "$BG_CMD"
}; bg_polite
SH;
    }

    /**
     * List snapshot files via `restic ls --json` for the JetBackup-style File Manager browser.
     *
     * @return array<int, array{name: string, type: string, path: string, size: int, mode: string, mtime: string}>
     */
    public function listFiles(WhmServer $server, CpanelAccount $account, StorageRepository $repository, string $snapshotId, ?string $subPath = null): array
    {
        $this->sshRunner->assertValidUsername($account->username);
        $env = $this->buildEnv($account, $repository);

        $cmd = sprintf('restic ls %s --json', escapeshellarg($snapshotId));
        if ($subPath !== null && $subPath !== '') {
            $cmd .= ' '.escapeshellarg($subPath);
        }

        $result = $this->sshRunner->run($server, $cmd, $env, 60);
        if ($result['exit_code'] !== 0) {
            throw new RuntimeException("Failed to list files in snapshot {$snapshotId}: {$result['stderr']}");
        }

        return $this->parseNdjsonFileList($result['stdout']);
    }

    /**
     * Verify repository integrity checksums (`restic check --read-data-subset=5%`).
     */
    public function checkIntegrity(WhmServer $server, CpanelAccount $account, StorageRepository $repository): bool
    {
        $env = $this->buildEnv($account, $repository);
        // Outside the LVE with the same caps as a backup; `timeout` stops it on the server too
        // (killing only the SSH session would leave restic running there).
        $cmd = self::politeHeavyCommand('timeout 3300 restic check --read-data-subset=1/20 --retry-lock 30m --json', '/root');

        $result = $this->sshRunner->run($server, $cmd, $env, 3600);

        return $result['exit_code'] === 0;
    }

    /**
     * Enforce strict 7-day rolling retention (`restic forget --keep-within 7d --prune`),
     * aborting if fewer than 1 verified snapshot exists within the last 7 days (FR-4.3).
     */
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
                'reason' => "Safety guard triggered: only {$recentVerifiedCount} verified snapshot(s) exist in the past {$keepDays} days (minimum {$minVerified} required).",
            ];
        }

        $env = $this->buildEnv($account, $repository);
        $cmd = sprintf(
            'timeout 3300 restic forget --keep-within %dd --prune --retry-lock 30m --json',
            $keepDays
        );
        $cmd = self::politeHeavyCommand($cmd, '/root');

        $result = $this->sshRunner->run($server, $cmd, $env, 3600);
        if ($result['exit_code'] !== 0) {
            throw new RuntimeException("Restic prune failed for {$account->username}: {$result['stderr']}");
        }

        return [
            'aborted' => false,
            'output' => $result['stdout'],
        ];
    }

    /**
     * Parse Restic --json NDJSON stream and extract the final `summary` record.
     *
     * @return array{snapshot_id: string, short_id: string, size_bytes: int, files_new: int, files_changed: int, raw: array}
     */
    public function parseNdjsonSummary(string $ndjson): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($ndjson)) ?: [];
        $summary = null;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded) && ($decoded['message_type'] ?? null) === 'summary') {
                $summary = $decoded;
            }
        }

        if ($summary === null || empty($summary['snapshot_id'])) {
            throw new RuntimeException('Restic JSON stream did not emit a valid summary message.');
        }

        $snapshotId = (string) $summary['snapshot_id'];

        return [
            'snapshot_id' => $snapshotId,
            'short_id' => substr($snapshotId, 0, 8),
            'size_bytes' => (int) ($summary['total_bytes_processed'] ?? 0),
            'files_new' => (int) ($summary['files_new'] ?? 0),
            'files_changed' => (int) ($summary['files_changed'] ?? 0),
            'raw' => $summary,
        ];
    }

    /**
     * Parse `restic ls --json` NDJSON output into normalized file entries.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseNdjsonFileList(string $ndjson): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($ndjson)) ?: [];
        $entries = [];

        foreach ($lines as $line) {
            $decoded = json_decode(trim($line), true);
            if (! is_array($decoded) || ($decoded['struct_type'] ?? '') !== 'node') {
                continue;
            }
            $entries[] = [
                'name' => (string) ($decoded['name'] ?? ''),
                'type' => (string) ($decoded['type'] ?? 'file'),
                'path' => (string) ($decoded['path'] ?? ''),
                'size' => (int) ($decoded['size'] ?? 0),
                'mode' => (string) ($decoded['mode'] ?? ''),
                'mtime' => (string) ($decoded['mtime'] ?? ''),
            ];
        }

        return $entries;
    }

    /**
     * Run a local Restic process directly (used for staging/testing/local repositories)
     * with credentials injected strictly via Process $env.
     */
    public function runLocal(array $args, array $env, int $timeout = 300): Process
    {
        $process = new Process(array_merge(['restic'], $args), null, $env, null, $timeout);
        $process->run();

        return $process;
    }
}
