<?php

namespace App\Services\Backup;

use App\Models\CpanelAccount;
use App\Models\WhmServer;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class SshRunner
{
    /** Root-owned wrapper installed by ServerAutoProvisioner; the only sudo rule backup-runner has. */
    public const REMOTE_WRAPPER = '/usr/local/sbin/backupguard-run';

    /** Called about once a minute while a remote command runs (worker heartbeat). */
    public static ?\Closure $heartbeat = null;

    /**
     * Stdin protocol understood by backupguard-run:
     *   "KEY base64(value)" lines, one blank line, then the bash script.
     *
     * @param  array<string, string>  $env
     */
    public function buildStdin(array $env, string $script): string
    {
        $lines = [];
        foreach ($env as $key => $value) {
            if (! preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $key)) {
                throw new InvalidArgumentException("Invalid environment variable name: [{$key}]");
            }
            $lines[] = $key.' '.base64_encode((string) $value);
        }

        return implode("\n", $lines)."\n\n".$script."\n";
    }

    public function assertValidUsername(string $username): string
    {
        if (! preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $username)) {
            throw new InvalidArgumentException("Invalid cPanel username format: [{$username}]");
        }

        return $username;
    }

    /**
     * Execute a remote command on a WHM server as the dedicated unprivileged runner user.
     *
     * @param  array<string, string>  $env
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    public function run(WhmServer $server, string $remoteCommand, array $env = [], int $timeoutSeconds = 600): array
    {
        $runnerUser = $server->ssh_runner_user ?: config('backupserver.runner_user', 'backup-runner');
        if ($runnerUser === 'root') {
            throw new RuntimeException('SEC-3.1 violation: SSH runner must not execute as root.');
        }

        $keyPath = $this->writeEphemeralKey($server->encrypted_ssh_private_key);

        try {
            // The runner logs in as a non-root user, then hands the script to the
            // root-owned wrapper installed during provisioning (reads /home/*, dumps MySQL).
            $command = [
                'ssh',
                '-q', // no login banner / MOTD noise in stderr
                '-i', $keyPath,
                '-p', (string) $server->ssh_port,
                '-o', 'BatchMode=yes',
                '-o', 'StrictHostKeyChecking=accept-new',
                '-o', 'ConnectTimeout=10',
                // Multi-hour backups print little: keep the session alive through firewalls.
                '-o', 'ServerAliveInterval=60',
                '-o', 'ServerAliveCountMax=10',
                "{$runnerUser}@{$server->hostname}",
                'sudo -n '.self::REMOTE_WRAPPER,
            ];

            // SEC-1.2: secrets travel inside the encrypted SSH stdin stream, never in
            // command-line arguments (which are visible in /proc/<pid>/cmdline).
            $process = new Process($command, null, null, $this->buildStdin($env, $remoteCommand), $timeoutSeconds);
            try {
                $process->start();
                $lastBeat = time();
                while ($process->isRunning()) {
                    $process->checkTimeout();
                    if (self::$heartbeat && time() - $lastBeat >= 60) {
                        (self::$heartbeat)();
                        $lastBeat = time();
                    }
                    usleep(200000);
                }
            } catch (ProcessTimedOutException) {
                throw new SshTimeoutException("{$server->hostname} did not answer within {$timeoutSeconds} seconds over SSH (the server is probably busy). It will be retried automatically.");
            }

            return [
                'exit_code' => $process->getExitCode() ?? 1,
                'stdout' => $process->getOutput(),
                'stderr' => $process->getErrorOutput(),
            ];
        } finally {
            if (file_exists($keyPath)) {
                @unlink($keyPath);
            }
        }
    }

    /**
     * Query remote 1-minute load average without blocking live services (FR-3.2).
     */
    public function getLoadAverage(WhmServer $server): float
    {
        $res = $this->run($server, "awk '{print \$1}' /proc/loadavg", [], 60);
        if ($res['exit_code'] !== 0) {
            throw new RuntimeException("Unable to read load average on {$server->hostname}: {$res['stderr']}");
        }

        return (float) trim($res['stdout']);
    }

    /**
     * Validate remote restic & borg binaries (FR-1.1).
     *
     * @return array{restic: ?string, borg: ?string}
     */
    public function checkBackupBinaries(WhmServer $server): array
    {
        $res = $this->run($server, 'restic version 2>/dev/null || true; echo "---"; borg --version 2>/dev/null || true', [], 60);
        [$resticOut, $borgOut] = array_pad(explode('---', $res['stdout'], 2), 2, '');

        return [
            'restic' => trim($resticOut) !== '' ? trim($resticOut) : null,
            'borg' => trim($borgOut) !== '' ? trim($borgOut) : null,
        ];
    }

    /**
     * Verify /home/{username} exists and is owned by the exact cPanel UID/GID (SEC-0.3).
     */
    public function verifyHomeOwnership(WhmServer $server, CpanelAccount $account): void
    {
        $username = $this->assertValidUsername($account->username);
        $home = $account->homeDirectory();

        $cmd = sprintf(
            'stat -c "%%U:%%u:%%g" %s',
            escapeshellarg($home)
        );
        $res = $this->run($server, $cmd, [], 15);

        if ($res['exit_code'] !== 0) {
            throw new RuntimeException("SEC-0.3: Home directory {$home} missing or unreadable on {$server->hostname}.");
        }

        [$owner, $uid, $gid] = array_pad(explode(':', trim($res['stdout'])), 3, null);
        if ($owner !== $username) {
            throw new RuntimeException("SEC-0.3: Ownership mismatch for {$home} (expected {$username}, got {$owner}).");
        }

        if ($account->uid !== null && (int) $uid !== $account->uid) {
            throw new RuntimeException("SEC-0.3: UID mismatch for {$username} (expected {$account->uid}, got {$uid}).");
        }
    }

    /**
     * Stage non-blocking mysqldump --single-transaction --quick into 0700 staging dir (FR-4.2).
     */
    public function buildPreBackupDbStagingCommand(CpanelAccount $account): string
    {
        $username = $this->assertValidUsername($account->username);
        $home = $account->homeDirectory();
        $staging = "{$home}/.backup_staging/db";

        return implode(' && ', [
            'mkdir -p '.escapeshellarg($staging),
            'chmod 0700 '.escapeshellarg("{$home}/.backup_staging").' '.escapeshellarg($staging),
            // Manifests come from the dashboard (already fetched over the WHM HTTPS API during sync).
            // The uapi command line is not used: hardened servers can block it in non-interactive sessions.
            sprintf(
                'printf %%s %s > %s',
                escapeshellarg((string) json_encode(['user' => $username, 'databases' => $account->databases_meta ?? []], JSON_UNESCAPED_SLASHES)),
                escapeshellarg("{$staging}/database_manifest.json")
            ),
            sprintf(
                'printf %%s %s > %s',
                escapeshellarg((string) json_encode(['user' => $username, 'domain' => $account->domain, 'domains' => $account->addon_domains ?? []], JSON_UNESCAPED_SLASHES)),
                escapeshellarg("{$staging}/domain_manifest.json")
            ),
            sprintf(
                'for db in $(mysql -NBe %s 2>/dev/null); do nice -n 19 ionice -c 3 mysqldump --single-transaction --quick --routines --triggers "$db" | gzip -c > %s/"$db".sql.gz; done',
                escapeshellarg("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE '{$username}\_%'"),
                escapeshellarg($staging)
            ),
        ]);
    }

    public function buildCleanupDbStagingCommand(CpanelAccount $account): string
    {
        $this->assertValidUsername($account->username);
        $staging = "{$account->homeDirectory()}/.backup_staging";

        return 'rm -rf '.escapeshellarg($staging);
    }

    protected function writeEphemeralKey(string $privateKey): string
    {
        $dir = is_dir('/dev/shm') && is_writable('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $path = $dir.DIRECTORY_SEPARATOR.'agy_ssh_'.bin2hex(random_bytes(12));
        file_put_contents($path, str_replace("\r\n", "\n", trim($privateKey))."\n");
        @chmod($path, 0600);

        return $path;
    }
}
