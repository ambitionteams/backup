<?php

namespace App\Services\Provisioning;

use App\Models\StorageRepository;
use App\Models\WhmServer;
use App\Services\Backup\SshRunner;
use App\Services\Security\SecurityLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Crypt\RSA;
use phpseclib4\Net\SFTP;
use phpseclib4\Net\SSH2;
use RuntimeException;

/**
 * Turns "URL + root username + root password" into a fully configured node.
 *
 * The admin only types credentials; everything else (API token, SSH key,
 * runner user, load threshold, isolated folder, vault link) is discovered
 * or generated here over SSH, in a queued job.
 */
class ServerAutoProvisioner
{
    private const RUNNER_USER = 'backup-runner';

    /** Restic release used when the OS has no restic package. */
    public const RESTIC_VERSION = '0.20.0';

    /**
     * Downloads the official restic release, checks it against the release's
     * SHA256SUMS and installs it as /usr/local/bin/restic. Touches nothing else.
     */
    public static function resticBinaryInstallScript(): string
    {
        $v = self::RESTIC_VERSION;

        return <<<SH
set -e
case "\$(uname -m)" in x86_64|amd64) A=amd64;; aarch64|arm64) A=arm64;; *) echo "unsupported CPU \$(uname -m)"; exit 1;; esac
F=restic_{$v}_linux_\$A.bz2
T=\$(mktemp -d); trap 'rm -rf "\$T"' EXIT; cd "\$T"
U=https://github.com/restic/restic/releases/download/v{$v}
if command -v curl >/dev/null 2>&1; then curl -fsSL -o "\$F" "\$U/\$F"; curl -fsSL -o SHA256SUMS "\$U/SHA256SUMS"; else wget -q -O "\$F" "\$U/\$F"; wget -q -O SHA256SUMS "\$U/SHA256SUMS"; fi
grep " \$F\\\$" SHA256SUMS | sha256sum -c - >/dev/null
bunzip2 -c "\$F" > restic
install -m 0755 restic /usr/local/bin/restic
echo installed
SH;
    }

    private const VAULT_KEY_FILE = '.ssh/backupguard_vault';

    /** @var list<string> */
    private array $log = [];

    public function __construct(
        private readonly SecurityLogger $securityLogger
    ) {}

    /**
     * Parse user-supplied WHM URL / hostname / IP into normalized host and WHM port.
     *
     * @return array{hostname: string, whm_port: int, whm_url: string}
     */
    public static function parseWhmEndpoint(string $input, int $defaultPort = 2087): array
    {
        $trimmed = trim($input);
        if (! str_contains($trimmed, '://')) {
            $trimmed = 'https://'.$trimmed;
        }

        $parsed = parse_url($trimmed);
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $port = (int) ($parsed['port'] ?? $defaultPort);
        $port = $port > 0 ? $port : $defaultPort;

        if ($host === '' || ! preg_match('/^[a-z0-9.\-]+$/', $host)) {
            throw new RuntimeException('Invalid WHM URL or IP address.');
        }

        return [
            'hostname' => $host,
            'whm_port' => $port,
            'whm_url' => "https://{$host}:{$port}",
        ];
    }

    /**
     * Folder prefix that keeps this server's backups apart from every other
     * server's (and from any backups already on the vault disk).
     */
    public static function isolatedPrefixFor(string $hostname): string
    {
        return 'servers/'.Str::slug(str_replace('.', '-', $hostname));
    }

    /**
     * Load threshold = 80% of CPU cores. Above this 1-minute load average the
     * backup waits, so live websites never slow down because of a backup.
     */
    public static function loadThresholdForCores(int $cores): float
    {
        return max(1.0, round(max(1, $cores) * 0.8, 1));
    }

    /**
     * Connect to WHM server via SSH (root + password), then automatically:
     * 1) Read hostname, IP, CPU cores, current load
     * 2) Create a non-root backup-runner user with a fresh RSA-4096 key
     * 3) Install Restic if missing
     * 4) Create a dedicated WHM API token via `whmapi1 api_token_create`
     * 5) Link the server to every ready backup vault (SFTP key + ssh config)
     * 6) Wipe the root password from the DB (least privilege)
     */
    public function provisionWhmServer(WhmServer $server, ?SSH2 $sshOverride = null): WhmServer
    {
        $this->log = [];
        $server->update(['provisioning_status' => 'provisioning', 'provisioning_log' => null]);

        try {
            $ssh = $sshOverride ?? $this->connectSsh(
                $server->hostname,
                $server->ssh_port,
                $server->whm_username ?: 'root',
                $server->encrypted_root_password,
                null
            );
            $ssh->setTimeout(600);
            $this->note("SSH login as {$server->whm_username}@{$server->hostname}:{$server->ssh_port} OK");

            // 1. Discover facts about the box
            $remoteHostname = trim((string) $ssh->exec('hostname -f 2>/dev/null || hostname'));
            // Every address the box owns, plus what its hostname resolves to from here
            // (covers NAT where the public IP is not on any interface).
            $ips = preg_split('/\s+/', trim((string) $ssh->exec('hostname -I'))) ?: [];
            $resolved = gethostbyname($server->hostname);
            $ips[] = $resolved !== $server->hostname ? $resolved : '';
            if (filter_var($server->hostname, FILTER_VALIDATE_IP)) {
                $ips[] = $server->hostname;
            }
            $ips = array_values(array_unique(array_filter($ips, fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP))));
            $allowedCidrs = implode(',', array_map(fn ($ip) => str_contains($ip, ':') ? "{$ip}/128" : "{$ip}/32", $ips));
            $cores = max(1, (int) trim((string) $ssh->exec('nproc 2>/dev/null || grep -c ^processor /proc/cpuinfo')));
            $loadAvg = (float) trim((string) $ssh->exec("awk '{print \$1}' /proc/loadavg"));
            $threshold = self::loadThresholdForCores($cores);
            $concurrency = $cores >= 8 ? 2 : 1;
            $this->note("Detected {$cores} CPU cores, load {$loadAvg}; backups pause above load {$threshold}");

            $this->runOrFail($ssh, 'test -x /usr/local/cpanel/bin/whmapi1 || command -v whmapi1', 'This server does not look like a cPanel/WHM server (whmapi1 not found).');

            // 2. Non-root backup-runner user + its SSH key (SEC-3.1)
            $runnerUser = self::RUNNER_USER;
            $keyPair = RSA::createKey(4096);
            $privateKeyPem = $keyPair->toString('OpenSSH');
            $publicKeyLine = trim($keyPair->getPublicKey()->toString('OpenSSH'))." backupguard@{$server->hostname}";

            // One sudo rule only: the root wrapper that reads secrets from stdin.
            $sudoersContent = implode("\n", [
                "Defaults:{$runnerUser} !requiretty",
                "{$runnerUser} ALL=(root) NOPASSWD: ".SshRunner::REMOTE_WRAPPER,
            ]);
            $home = "/home/{$runnerUser}";

            $this->runOrFail($ssh, implode(' && ', [
                sprintf('(id %1$s >/dev/null 2>&1 || useradd -m -s /bin/bash %1$s)', escapeshellarg($runnerUser)),
                "mkdir -p {$home}/.ssh && chmod 700 {$home}/.ssh",
                sprintf('printf %s >> %s/.ssh/authorized_keys', escapeshellarg($publicKeyLine."\n"), $home),
                "sort -u {$home}/.ssh/authorized_keys -o {$home}/.ssh/authorized_keys",
                "chmod 600 {$home}/.ssh/authorized_keys && chown -R {$runnerUser}:{$runnerUser} {$home}/.ssh",
                sprintf('printf %s > /etc/sudoers.d/backup-runner.tmp', escapeshellarg($sudoersContent."\n")),
                'visudo -cf /etc/sudoers.d/backup-runner.tmp >/dev/null',
                'chmod 440 /etc/sudoers.d/backup-runner.tmp && mv /etc/sudoers.d/backup-runner.tmp /etc/sudoers.d/backup-runner',
            ]), 'Could not create the backup-runner user');
            $this->note("Created user {$runnerUser} with a new RSA-4096 key and limited sudo rights");

            $this->runOrFail($ssh, 'test -x /usr/bin/sudo || command -v sudo', 'sudo is not installed on this server (it is needed for the backup-runner user). Install the "sudo" package, then press Retry Setup.');
            $this->excludeFromCageFs($ssh, $runnerUser);
            $this->exemptFromLve($ssh, $runnerUser);

            // 3. Restic (only installs a package, never restarts web/DB services)
            $ssh->setTimeout(300);
            $ssh->exec('command -v restic >/dev/null 2>&1 || { (dnf install -y epel-release && dnf install -y restic) >/dev/null 2>&1 || (yum install -y epel-release && yum install -y restic) >/dev/null 2>&1 || (apt-get update -qq && apt-get install -y restic) >/dev/null 2>&1; }');
            $resticVersion = trim((string) $ssh->exec('PATH=/usr/local/bin:$PATH restic version 2>/dev/null'));
            if (! str_contains($resticVersion, 'restic '.self::RESTIC_VERSION.' ')) {
                // Missing or older than the tested release (OS packages are often old): install the
                // official binary to /usr/local/bin, which comes first in PATH. Nothing else changes.
                $this->note(($resticVersion === '' ? 'Restic not installed' : "Found {$resticVersion}").'; installing the official restic '.self::RESTIC_VERSION.' binary from GitHub');
                $out = (string) $ssh->exec("( ".self::resticBinaryInstallScript()."\n) 2>&1");
                $newVersion = trim((string) $ssh->exec('PATH=/usr/local/bin:$PATH restic version 2>/dev/null'));
                if ($newVersion === '' && $resticVersion === '') {
                    $tail = implode(' | ', array_slice(array_filter(array_map('trim', explode("\n", $out))), -3));
                    throw new RuntimeException('Restic could not be installed (dnf/yum/apt and GitHub download failed). '.$tail.' Install it manually: see the BackupGuard README, then press Retry Setup.');
                }
                if (! str_contains($newVersion, 'restic '.self::RESTIC_VERSION.' ')) {
                    $this->note('Could not upgrade restic from GitHub; keeping '.($newVersion ?: $resticVersion));
                }
                $resticVersion = $newVersion ?: $resticVersion;
            }
            $ssh->setTimeout(600);
            $borgVersion = trim((string) $ssh->exec('borg --version 2>/dev/null')) ?: null;
            $this->note("Restic ready: {$resticVersion}");

            $this->installRemoteTooling($ssh);
            $this->note('Installed root wrapper '.SshRunner::REMOTE_WRAPPER.' and restic SFTP shim');

            // 4. Dedicated WHM API token (recreated on every provisioning run)
            $tokenName = 'backupguard_'.substr(preg_replace('/[^a-z0-9]/', '', strtolower((string) $server->id)), -8);
            $ssh->exec(sprintf('/usr/local/cpanel/bin/whmapi1 api_token_revoke token_name=%s >/dev/null 2>&1', escapeshellarg($tokenName)));
            $apiOut = (string) $ssh->exec(sprintf('/usr/local/cpanel/bin/whmapi1 --output=json api_token_create token_name=%s 2>&1', escapeshellarg($tokenName)));
            $whmToken = json_decode((string) strstr($apiOut, '{'), true)['data']['token'] ?? null;
            if (empty($whmToken)) {
                // The whmapi1 command line can be blocked by server hardening; use WHM's HTTPS API instead.
                $this->note('whmapi1 command failed ('.Str::limit(trim(preg_replace('/\s+/', ' ', $apiOut)), 160).'); creating the token through the WHM HTTPS API instead');
                $whmToken = $this->createTokenOverHttps($server, $tokenName);
            }
            $this->note("Created WHM API token \"{$tokenName}\"");

            $displayName = $server->name;
            if ($displayName === '' || $displayName === $server->hostname) {
                $displayName = $remoteHostname !== '' ? $remoteHostname : $server->hostname;
            }

            $server->update([
                'name' => $displayName,
                'encrypted_whm_token' => $whmToken,
                'encrypted_ssh_private_key' => $privateKeyPem,
                'ssh_runner_user' => $runnerUser,
                'allowed_ip_cidr' => $allowedCidrs !== '' ? $allowedCidrs : $server->allowed_ip_cidr,
                'max_load_threshold' => $threshold,
                'max_concurrent_backups' => $concurrency,
                'restic_version' => $resticVersion,
                'borg_version' => $borgVersion,
                'last_load_avg' => $loadAvg,
            ]);

            // 5. Link to every backup vault that is already provisioned
            foreach ($this->readyVaults() as $vault) {
                $this->linkServerToVault($server, $vault, $ssh, asRoot: true);
            }

            // 6. "Backup & Restore" icon inside cPanel for every account (non-fatal)
            $pluginInstalled = false;
            try {
                $this->installCpanelPlugin($ssh, $server);
                $pluginInstalled = true;
            } catch (\Throwable $e) {
                $this->note('cPanel plugin not installed: '.$e->getMessage());
            }

            // 7. Self-test through the exact path backups use: dashboard -> ssh backup-runner -> sudo wrapper
            if ($sshOverride === null) {
                $test = app(SshRunner::class)->run($server->fresh(), 'echo backupguard-selftest-ok', [], 60);
                if (! str_contains($test['stdout'], 'backupguard-selftest-ok')) {
                    throw new RuntimeException('Self-test failed (dashboard -> backup-runner -> sudo wrapper): '.Str::limit(trim($test['stderr'].' '.$test['stdout']), 300));
                }
                $this->note('Self-test OK: backup-runner can run the backup wrapper');
            }

            // 8. Done: forget the root password
            $server->update([
                'cpanel_plugin_installed' => $pluginInstalled,
                'encrypted_root_password' => null,
                'status' => 'active',
                'provisioning_status' => 'ready',
                'provisioning_log' => implode("\n", $this->log),
                'last_health_check_at' => now(),
                'last_health_error' => null,
            ]);

            $this->securityLogger->log(
                action: 'server.auto_provisioned',
                actorType: 'system',
                actorId: 'ServerAutoProvisioner',
                severity: 'info',
                metadata: ['whm_server_id' => $server->id, 'hostname' => $server->hostname, 'cores' => $cores]
            );

            return $server->fresh();
        } catch (\Throwable $e) {
            $this->note('FAILED: '.$e->getMessage());
            $server->update([
                'provisioning_status' => 'failed',
                'provisioning_log' => implode("\n", $this->log),
                'last_health_error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Prepare a dedicated SSH backup server: create backup-runner, pick the
     * disk with the most free space, create an isolated folder there, then
     * link every already-provisioned WHM server to it.
     * Existing folders on that server (e.g. other cPanel backups) are never touched.
     */
    public function provisionBackupVault(StorageRepository $repo, ?SSH2 $sshOverride = null): StorageRepository
    {
        if ($repo->driver !== 'local_ssh') {
            $repo->update(['provisioning_status' => 'ready']);

            return $repo;
        }

        $this->log = [];
        $repo->update(['provisioning_status' => 'provisioning']);

        try {
            $ssh = $sshOverride ?? $this->connectSsh(
                (string) $repo->ssh_host,
                (int) ($repo->ssh_port ?: 22),
                (string) ($repo->ssh_username ?: 'root'),
                $repo->encrypted_ssh_password,
                null
            );
            $ssh->setTimeout(120);

            $runnerUser = self::RUNNER_USER;
            $keyPair = RSA::createKey(4096);
            $privateKeyPem = $keyPair->toString('OpenSSH');
            $publicKeyLine = trim($keyPair->getPublicKey()->toString('OpenSSH')).' backupguard-vault';

            // Destination path chosen by the admin (like a JetBackup destination path).
            $bucket = self::assertSafeVaultPath((string) $repo->bucket);
            $vaultDir = $bucket.'/'.trim($repo->base_path, '/');
            $freeGb = (int) trim((string) $ssh->exec(sprintf(
                "p=%s; while [ ! -e \"\$p\" ]; do p=\$(dirname \"\$p\"); done; df -P -BG \"\$p\" | awk 'NR==2 {print \$4}' | tr -d G",
                escapeshellarg($bucket)
            )));
            $this->note("Destination {$bucket} ({$freeGb} GB free); backups go to {$vaultDir}");

            // A cPanel (or any non-root) account login: store backups in that account itself.
            if (trim((string) $ssh->exec('id -u')) !== '0') {
                $this->prepareAccountVault($ssh, $repo, $bucket, $vaultDir, $publicKeyLine);
                $repo->update([
                    'encrypted_ssh_private_key' => $privateKeyPem,
                    'encrypted_ssh_password' => null, // account password no longer needed
                ]);

                return $this->finishVault($repo);
            }

            $home = "/home/{$runnerUser}";
            $ssh->exec(sprintf('id %1$s >/dev/null 2>&1 || useradd -m -s /bin/bash %1$s', escapeshellarg($runnerUser)));
            $this->excludeFromCageFs($ssh, $runnerUser);
            $this->runOrFail($ssh, implode(' && ', [
                sprintf('(id %1$s >/dev/null 2>&1 || useradd -m -s /bin/bash %1$s)', escapeshellarg($runnerUser)),
                "mkdir -p {$home}/.ssh && chmod 700 {$home}/.ssh",
                sprintf('printf %s >> %s/.ssh/authorized_keys', escapeshellarg($publicKeyLine."\n"), $home),
                "sort -u {$home}/.ssh/authorized_keys -o {$home}/.ssh/authorized_keys",
                "chmod 600 {$home}/.ssh/authorized_keys && chown -R {$runnerUser}:{$runnerUser} {$home}/.ssh",
                // Only our own sub-folder is created/owned; files already in the destination are untouched.
                sprintf('mkdir -p %1$s && chown %2$s:%2$s %1$s && chmod 750 %1$s', escapeshellarg($vaultDir), $runnerUser),
                // backup-runner may need to pass through parent folders (e.g. /backup is 0711/0700):
                // grant traverse-only (x) via ACL, falling back to o+x. Nothing is made readable.
                sprintf(
                    'd=$(dirname %1$s); while [ "$d" != "/" ]; do setfacl -m u:%2$s:x "$d" 2>/dev/null || chmod o+x "$d"; d=$(dirname "$d"); done',
                    escapeshellarg($vaultDir),
                    $runnerUser
                ),
                sprintf('su -s /bin/sh %s -c %s', $runnerUser, escapeshellarg('touch '.escapeshellarg($vaultDir.'/.write-test').' && rm -f '.escapeshellarg($vaultDir.'/.write-test'))),
            ]), 'Could not prepare the destination folder');
            $this->note("Created user {$runnerUser}; it can write only inside {$vaultDir}");

            $repo->update([
                'ssh_username' => $runnerUser,
                'encrypted_ssh_private_key' => $privateKeyPem,
                'encrypted_ssh_password' => null, // root password no longer needed
            ]);

            return $this->finishVault($repo);
        } catch (\Throwable $e) {
            $this->note('FAILED: '.$e->getMessage());
            $repo->update(['provisioning_status' => 'failed', 'provisioning_log' => implode("\n", $this->log)]);
            throw $e;
        }
    }

    /**
     * Destination given as a cPanel account login instead of root: backups live in a
     * folder inside that account's home, written over SFTP as that account. Nothing on
     * the server outside the account is touched, and the key we add can only be used
     * for SFTP (no shell, no port forwarding).
     */
    protected function prepareAccountVault(SSH2 $ssh, StorageRepository $repo, string $bucket, string $vaultDir, string $publicKeyLine): void
    {
        $user = (string) $repo->ssh_username;
        $home = rtrim(trim((string) $ssh->exec('printf %s "$HOME"')), '/');

        if ($home === '' || ! str_starts_with($home, '/')) {
            throw new RuntimeException("Could not read the home folder of {$user}.");
        }
        if (! str_starts_with($bucket.'/', $home.'/') || $bucket === $home) {
            throw new RuntimeException("With a cPanel account login the path must be a folder inside its home, for example {$home}/backups (you gave {$bucket}).");
        }
        // Keep backups away from the account's website files and mail.
        foreach (['public_html', 'www', 'mail', 'etc', '.ssh', 'tmp'] as $reserved) {
            if (str_starts_with($bucket.'/', "{$home}/{$reserved}/")) {
                throw new RuntimeException("Do not store backups inside {$home}/{$reserved}. Use a separate folder such as {$home}/backups.");
            }
        }

        $this->runOrFail($ssh, implode(' && ', [
            'umask 077',
            sprintf('mkdir -p %1$s && chmod 700 %2$s %1$s', escapeshellarg($vaultDir), escapeshellarg($bucket)),
            'mkdir -p "$HOME/.ssh" && chmod 700 "$HOME/.ssh"',
            // "restrict": the key works for SFTP only (no pty, no forwarding).
            sprintf('printf %s >> "$HOME/.ssh/authorized_keys"', escapeshellarg('restrict '.$publicKeyLine."\n")),
            'sort -u "$HOME/.ssh/authorized_keys" -o "$HOME/.ssh/authorized_keys"',
            'chmod 600 "$HOME/.ssh/authorized_keys"',
            sprintf('touch %1$s && rm -f %1$s', escapeshellarg($vaultDir.'/.write-test')),
        ]), 'Could not prepare the destination folder in the cPanel account');

        $this->note("Using cPanel account {$user}: backups are written to {$vaultDir} over SFTP; nothing outside this account is changed");
        $this->note("Make sure the account's disk quota is large enough (or unlimited) and that WHM's own backup skips {$bucket}");
    }

    /**
     * Connect every ready WHM server to the new destination and mark it ready.
     */
    protected function finishVault(StorageRepository $repo): StorageRepository
    {
        foreach (WhmServer::where('provisioning_status', 'ready')->get() as $server) {
            try {
                $this->linkServerToVault($server, $repo->fresh());
            } catch (\Throwable $e) {
                $this->note("Could not link {$server->hostname}: {$e->getMessage()}");
            }
        }

        $repo->update(['provisioning_status' => 'ready', 'provisioning_log' => implode("\n", $this->log)]);

        return $repo->fresh();
    }

    /**
     * Give the WHM server's backup-runner the vault key and an ssh_config
     * entry, so `restic -r sftp:backup-runner@vault:/...` works without prompts.
     * Runs as backup-runner itself (writes only into its own home).
     */
    public function linkServerToVault(WhmServer $server, StorageRepository $vault, ?SSH2 $rootSsh = null, bool $asRoot = false): void
    {
        if ($vault->driver !== 'local_ssh' || empty($vault->encrypted_ssh_private_key)) {
            return;
        }

        $runnerUser = $server->ssh_runner_user ?: self::RUNNER_USER;
        $home = "/home/{$runnerUser}";
        $keyFile = "{$home}/".self::VAULT_KEY_FILE.'_'.substr(md5($vault->id), 0, 8);
        $host = (string) $vault->ssh_host;
        $port = (int) ($vault->ssh_port ?: 22);

        $configBlock = implode("\n", [
            "# backupguard vault {$vault->id}",
            "Host {$host}",
            "    User {$vault->ssh_username}",
            "    Port {$port}",
            "    IdentityFile {$keyFile}",
            '    IdentitiesOnly yes',
            '    StrictHostKeyChecking accept-new',
            '    ServerAliveInterval 30',
            "# end backupguard vault {$vault->id}",
        ]);

        $marker = preg_quote("backupguard vault {$vault->id}", '/');
        $script = implode(' && ', [
            "mkdir -p {$home}/.ssh && chmod 700 {$home}/.ssh",
            sprintf('printf %%s %s > %s && chmod 600 %s', escapeshellarg(trim($vault->encrypted_ssh_private_key)."\n"), escapeshellarg($keyFile), escapeshellarg($keyFile)),
            "touch {$home}/.ssh/config",
            sprintf("sed -i '/# %s/,/# end %s/d' %s/.ssh/config", $marker, $marker, $home),
            sprintf('printf %%s %s >> %s/.ssh/config', escapeshellarg($configBlock."\n"), $home),
            "chmod 600 {$home}/.ssh/config",
        ]);

        if ($asRoot && $rootSsh) {
            $script .= " && chown -R {$runnerUser}:{$runnerUser} {$home}/.ssh";
            $ssh = $rootSsh;
        } else {
            $ssh = $this->connectSsh($server->hostname, $server->ssh_port, $runnerUser, null, $server->encrypted_ssh_private_key);
        }

        $this->runOrFail($ssh, $script, "Could not link {$server->hostname} to vault {$host}");

        // Prove it: can the WHM server reach the vault? Restic runs as root with this
        // same ssh_config (see restic shim), so testing as root also records the
        // vault's host key in root's known_hosts.
        $probe = trim((string) $ssh->exec(sprintf(
            'ssh -F %s -o BatchMode=yes -o ConnectTimeout=10 %s true 2>&1 && echo LINK_OK',
            escapeshellarg("{$home}/.ssh/config"),
            escapeshellarg($host)
        )));

        $this->note(str_ends_with($probe, 'LINK_OK')
            ? "Linked {$server->hostname} to vault {$host} (SSH test OK)"
            : "Linked {$server->hostname} to vault {$host}, but SSH test failed: ".Str::limit($probe, 200));
    }

    /**
     * @return Collection<int, StorageRepository>
     */
    protected function readyVaults()
    {
        return StorageRepository::where('driver', 'local_ssh')
            ->where('is_active', true)
            ->where('provisioning_status', 'ready')
            ->whereNotNull('encrypted_ssh_private_key')
            ->get();
    }

    /**
     * Destination path must be absolute, simple, and not a system directory.
     */
    public static function assertSafeVaultPath(string $path): string
    {
        $path = '/'.trim(trim($path), '/');

        if (! preg_match('#^/[A-Za-z0-9._\-/]+$#', $path) || str_contains($path, '..')) {
            throw new RuntimeException('Destination path must be an absolute path such as /backup/backupguard.');
        }

        $forbidden = ['/bin', '/boot', '/dev', '/etc', '/lib', '/lib64', '/proc', '/root', '/run', '/sbin', '/sys', '/usr', '/var/lib/mysql', '/var/cpanel', '/usr/local/cpanel'];
        foreach ($forbidden as $dir) {
            if ($path === $dir || str_starts_with($path, $dir.'/')) {
                throw new RuntimeException("Destination path cannot be inside {$dir}.");
            }
        }

        if (in_array($path, ['/', '/home', '/tmp', '/var'], true)) {
            throw new RuntimeException('Choose a dedicated folder, for example /backup/backupguard.');
        }

        return $path;
    }

    /**
     * Root wrapper + restic shim used by SshRunner for every backup/restore command.
     */
    protected function installRemoteTooling(SSH2 $ssh): void
    {
        $realRestic = trim((string) $ssh->exec('PATH=/usr/local/bin:/usr/bin:/bin command -v restic'));
        if ($realRestic === '' || str_contains($realRestic, 'backupguard')) {
            throw new RuntimeException('Could not locate the restic binary.');
        }

        $wrapper = (string) file_get_contents(base_path('deploy/remote/backupguard-run'));
        $shim = str_replace('__RESTIC_BIN__', $realRestic, (string) file_get_contents(base_path('deploy/remote/restic-shim')));

        $this->runOrFail($ssh, 'mkdir -p /usr/local/lib/backupguard/bin && chmod 755 /usr/local/lib/backupguard /usr/local/lib/backupguard/bin', 'Could not create /usr/local/lib/backupguard');
        $this->putFile($ssh, SshRunner::REMOTE_WRAPPER, $wrapper, '0700');
        $this->putFile($ssh, '/usr/local/lib/backupguard/bin/restic', $shim, '0755');
    }

    /**
     * Installs the "Backup & Restore" icon (Files group) in cPanel's Jupiter theme.
     * The page calls a root-only AdminBin module that signs the SSO request, so
     * the per-server secret is never readable by cPanel users.
     */
    protected function installCpanelPlugin(SSH2 $ssh, WhmServer $server): void
    {
        $this->runOrFail($ssh, 'test -x /usr/local/cpanel/scripts/install_plugin', 'install_plugin script not found');

        $secret = $server->encrypted_sso_secret ?: Str::random(64);
        $server->update(['encrypted_sso_secret' => $secret]);

        $apiUrl = route('api.v1.sso.token');
        if (! str_starts_with($apiUrl, 'https://')) {
            $this->note("Warning: APP_URL is not https ({$apiUrl}); the cPanel icon needs a public https dashboard URL.");
        }

        $ssoJson = json_encode([
            'whm_server_id' => $server->id,
            'api_url' => $apiUrl,
            'secret' => $secret,
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $dir = base_path('deploy/cpanel-plugin');
        $pkg = '/root/.backupguard-plugin';
        $theme = '/usr/local/cpanel/base/frontend/jupiter/backupguard';

        $this->runOrFail($ssh, implode(' && ', [
            'mkdir -p /etc/backupguard && chmod 700 /etc/backupguard',
            'mkdir -p /usr/local/cpanel/bin/admin/BackupGuard && chmod 755 /usr/local/cpanel/bin/admin/BackupGuard',
            "rm -rf {$pkg} && mkdir -p {$pkg} && chmod 700 {$pkg}",
            "mkdir -p {$theme} && chmod 755 {$theme}",
        ]), 'Could not create plugin folders');

        $this->putFile($ssh, '/etc/backupguard/sso.json', (string) $ssoJson, '0600');
        $this->putFile($ssh, '/usr/local/cpanel/bin/admin/BackupGuard/Sso', (string) file_get_contents("{$dir}/adminbin/Sso"), '0700');
        $this->putFile($ssh, '/usr/local/cpanel/bin/admin/BackupGuard/Sso.conf', "mode=full\n", '0644');
        $this->putFile($ssh, "{$theme}/index.live.pl", (string) file_get_contents("{$dir}/index.live.pl"), '0755');
        $this->putFile($ssh, "{$pkg}/install.json", (string) file_get_contents("{$dir}/install.json"), '0644');
        $this->putFile($ssh, "{$pkg}/backupguard.svg", (string) file_get_contents("{$dir}/backupguard.svg"), '0644');

        $this->runOrFail($ssh, implode(' && ', [
            "tar -czf /root/.backupguard-plugin.tar.gz -C {$pkg} install.json backupguard.svg",
            '(/usr/local/cpanel/scripts/uninstall_plugin /root/.backupguard-plugin.tar.gz --theme jupiter >/dev/null 2>&1 || true)',
            '/usr/local/cpanel/scripts/install_plugin /root/.backupguard-plugin.tar.gz --theme jupiter',
            "rm -rf {$pkg} /root/.backupguard-plugin.tar.gz",
        ]), 'install_plugin failed');

        $this->note('Installed "Backup & Restore" icon in cPanel (Files section) for all accounts');
    }

    /**
     * Upload a file as root:root with the given mode. Uses SFTP when available so the
     * content (e.g. the SSO secret) never appears in a remote command line.
     */
    protected function putFile(SSH2 $ssh, string $path, string $content, string $mode): void
    {
        $content = str_replace("\r\n", "\n", $content);
        $tmp = $path.'.bg-tmp';

        if ($ssh instanceof SFTP) {
            $this->runOrFail($ssh, sprintf('umask 077 && rm -f %1$s && : > %1$s', escapeshellarg($tmp)), "Could not write {$path}");
            $ssh->put($tmp, $content);
        } else {
            $this->runOrFail($ssh, sprintf('umask 077 && printf %%s %s | base64 -d > %s', escapeshellarg(base64_encode($content)), escapeshellarg($tmp)), "Could not write {$path}");
        }

        $this->runOrFail($ssh, sprintf(
            'chown root:root %1$s && chmod %3$s %1$s && mv -f %1$s %2$s',
            escapeshellarg($tmp),
            escapeshellarg($path),
            $mode
        ), "Could not install {$path}");
    }

    protected function runOrFail(SSH2 $ssh, string $command, string $error): string
    {
        $ssh->enableQuietMode();
        $out = (string) $ssh->exec($command);
        $status = $ssh->getExitStatus();

        if ($status !== null && $status !== 0) {
            $stderr = trim($ssh->getStdError());
            throw new RuntimeException($error.($stderr !== '' ? ': '.Str::limit($stderr, 300) : " (exit {$status})"));
        }

        return $out;
    }

    protected function note(string $line): void
    {
        $this->log[] = now()->format('H:i:s').' '.$line;
    }

    /**
     * CloudLinux CageFS puts new users in a cage without sudo, which breaks the backup wrapper.
     * Exclude only the backup-runner user (no restart, other users are untouched).
     */
    protected function excludeFromCageFs(SSH2 $ssh, string $user): void
    {
        $out = trim((string) $ssh->exec(sprintf(
            'if command -v cagefsctl >/dev/null 2>&1; then cagefsctl --disable %1$s >/dev/null 2>&1; cagefsctl --user-status %1$s 2>&1; else echo no-cagefs; fi',
            escapeshellarg($user)
        )));
        if ($out !== 'no-cagefs') {
            $this->note("CloudLinux CageFS: {$user} excluded from CageFS (status: ".Str::limit($out, 60).')');
        }
    }

    /**
     * CloudLinux pam_lve puts processes started through sudo inside the user's LVE
     * (small CPU/RAM/IO limits), which can kill or stall large backups. pam_lve skips
     * members of one group (normally "wheel"). The runner's password is locked, and we
     * verify the group does not grant password-less sudo before keeping the change.
     */
    protected function exemptFromLve(SSH2 $ssh, string $user): void
    {
        $u = escapeshellarg($user);
        $out = trim((string) $ssh->exec(<<<SH
if ! grep -qs pam_lve /etc/pam.d/sudo; then echo no-lve; exit 0; fi
g=\$(awk '/^[^#]*pam_lve/ {print \$NF}' /etc/pam.d/sudo | head -n1)
case "\$g" in ''|*[!A-Za-z0-9_-]*|[0-9]*) g=wheel;; esac
passwd -l {$u} >/dev/null 2>&1
usermod -aG "\$g" {$u} || { echo "usermod-failed"; exit 0; }
if sudo -l -U {$u} 2>/dev/null | grep -Eq 'NOPASSWD:[[:space:]]*ALL([[:space:]]|,|$)'; then
  gpasswd -d {$u} "\$g" >/dev/null 2>&1; echo "unsafe:\$g"; exit 0
fi
echo "ok:\$g"
SH));
        if ($out === 'no-lve') {
            return;
        }
        if (str_starts_with($out, 'ok:')) {
            $this->note("CloudLinux LVE: {$user} added to group ".substr($out, 3).' so backups do not run inside LVE limits (password locked; group gives no password-less sudo)');

            return;
        }
        $this->note("CloudLinux LVE: could not exempt {$user} ({$out}); backups will run inside LVE limits and may be slow or killed");
    }

    /**
     * Read-only check that a login works (and, if given, what state a folder is in).
     * Runs immediately, without the queue, and changes nothing on the remote server.
     *
     * @return list<string> human-readable result lines
     */
    public function testConnection(string $host, int $port, string $username, ?string $password, ?string $privateKey, ?string $path = null, ?SSH2 $sshOverride = null): array
    {
        $started = microtime(true);
        $ssh = $sshOverride ?? $this->connectSsh($host, $port, $username, $password, $privateKey);
        $ssh->setTimeout(20);

        $lines = [sprintf('SSH login %s@%s:%d OK (%d ms).', $username, $host, $port, (microtime(true) - $started) * 1000)];

        $uid = trim((string) $ssh->exec('id -u'));
        $lines[] = $uid === '0' ? 'Logged in as root.' : ($uid !== '' ? "Logged in as a normal account (uid {$uid})." : 'Shell commands are not allowed for this login (SFTP only).');

        if ($path !== null && $path !== '') {
            $state = trim((string) $ssh->exec(sprintf(
                'p=%s; if [ -d "$p" ]; then [ -w "$p" ] && echo writable || echo readonly; else echo missing; fi',
                escapeshellarg($path)
            )));
            $freeGb = trim((string) $ssh->exec(sprintf(
                "p=%s; while [ ! -e \"\$p\" ]; do p=\$(dirname \"\$p\"); done; df -P -BG \"\$p\" | awk 'NR==2 {print \$4}' | tr -d G",
                escapeshellarg($path)
            )));
            $lines[] = match ($state) {
                'writable' => "Folder {$path} exists and is writable.",
                'readonly' => "Folder {$path} exists but is NOT writable by {$username}.",
                'missing' => "Folder {$path} does not exist yet; setup will create it.",
                default => "Could not check folder {$path}.",
            };
            if (ctype_digit($freeGb)) {
                $lines[] = "Free disk space there: {$freeGb} GB.";
            }
        }

        return $lines;
    }

    /**
     * Create the API token with WHM's own HTTPS API (root login, certificate verified).
     */
    protected function createTokenOverHttps(WhmServer $server, string $tokenName): string
    {
        $base = rtrim((string) ($server->whm_url ?: "https://{$server->hostname}:".($server->whm_port ?: 2087)), '/');
        $http = fn () => Http::withBasicAuth($server->whm_username ?: 'root', (string) $server->encrypted_root_password)
            ->withOptions(['verify' => true])
            ->timeout(30)
            ->acceptJson();

        try {
            $http()->get("{$base}/json-api/api_token_revoke", ['api.version' => 1, 'token_name' => $tokenName]);
            $response = $http()->get("{$base}/json-api/api_token_create", ['api.version' => 1, 'token_name' => $tokenName]);
        } catch (\Throwable $e) {
            throw new RuntimeException("WHM HTTPS API at {$base} could not be reached: ".Str::limit($e->getMessage(), 200));
        }

        $token = $response->json('data.token');
        if (! $response->successful() || empty($token)) {
            $reason = $response->json('metadata.reason') ?: ('HTTP '.$response->status());
            throw new RuntimeException("Could not create a WHM API token (command line and HTTPS API both failed): {$reason}");
        }
        $this->note("Created WHM API token \"{$tokenName}\" through the WHM HTTPS API");

        return (string) $token;
    }
    protected function connectSsh(string $host, int $port, string $username, ?string $password, ?string $privateKey): SSH2
    {
        // SFTP extends SSH2: same exec() API, plus put() for secret-safe uploads.
        $ssh = new SFTP($host, $port, 20);

        if (! empty($privateKey)) {
            $loaded = PublicKeyLoader::load($privateKey);
            if ($ssh->login($username, $loaded)) {
                return $ssh;
            }
        }

        if (! empty($password) && $ssh->login($username, $password)) {
            return $ssh;
        }

        throw new RuntimeException("SSH login failed for {$username}@{$host}:{$port}. Check the IP, SSH port, username and password. For a cPanel account, shell (SSH) access must be enabled in WHM > Manage Shell Access.");
    }
}
