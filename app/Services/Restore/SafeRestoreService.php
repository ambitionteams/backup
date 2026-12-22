<?php

namespace App\Services\Restore;

use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\RestoreRequest;
use App\Services\Backup\BorgProcessRunner;
use App\Services\Backup\ResticProcessRunner;
use App\Services\Backup\SshRunner;
use App\Services\Security\SecurityLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

class SafeRestoreService
{
    public function __construct(
        private readonly SshRunner $sshRunner,
        private readonly ResticProcessRunner $resticRunner,
        private readonly BorgProcessRunner $borgRunner,
        private readonly SecurityLogger $securityLogger,
    ) {}

    /**
     * Canonicalize and strictly validate that a requested restore path lies within /home/{username}/ (SEC-3.2).
     */
    public function validatePathWithinHome(CpanelAccount $account, string $candidatePath): string
    {
        $username = $this->sshRunner->assertValidUsername($account->username);
        $homeDir = rtrim($account->homeDirectory(), '/');

        if (str_contains($candidatePath, "\0")) {
            $this->logTraversalAttempt($account, $candidatePath, 'Null byte in path');
            throw new PathTraversalException('Invalid null byte detected in restore path.');
        }

        $clean = str_replace('\\', '/', trim($candidatePath));
        if ($clean === '' || $clean === '/') {
            return $homeDir;
        }

        // If relative path is passed, anchor inside home directory.
        if (! str_starts_with($clean, '/')) {
            $clean = $homeDir.'/'.ltrim($clean, '/');
        }

        // Collapse '.' and '..' lexically first to detect traversal even when path doesn't exist yet on local host.
        $parts = [];
        foreach (explode('/', $clean) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if (count($parts) === 0) {
                    $this->logTraversalAttempt($account, $candidatePath, 'Root escape via ..');
                    throw new PathTraversalException("Path traversal blocked for [{$candidatePath}].");
                }
                array_pop($parts);
            } else {
                $parts[] = $segment;
            }
        }

        $normalized = '/'.implode('/', $parts);
        $requiredPrefix = $homeDir.'/';

        if ($normalized !== $homeDir && ! str_starts_with($normalized, $requiredPrefix)) {
            $this->logTraversalAttempt($account, $candidatePath, "Resolved path [{$normalized}] outside [{$homeDir}]");
            throw new PathTraversalException("Restore target [{$normalized}] escapes user home directory [{$homeDir}].");
        }

        // If the parent exists on the local filesystem, verify realpath() as well.
        $parent = dirname($normalized);
        if (is_dir($parent)) {
            $realParent = realpath($parent);
            $realHome = realpath($homeDir);
            if ($realParent !== false && $realHome !== false && $realParent !== $realHome && ! str_starts_with($realParent.'/', $realHome.'/')) {
                $this->logTraversalAttempt($account, $candidatePath, "Symlink parent escape via realpath [{$realParent}]");
                throw new PathTraversalException('Parent directory symlink escapes user home.');
            }
        }

        return $normalized;
    }

    /**
     * Scan a staged local extraction directory recursively for symlinks escaping allowed boundaries (SEC-3.2).
     * Immediately quarantines/removes staging and logs a critical security event on violation.
     */
    public function scanStagingForEscapeSymlinks(string $stagingDir, CpanelAccount $account, ?string $allowedTargetRoot = null): void
    {
        $realStaging = realpath($stagingDir);
        if ($realStaging === false || ! is_dir($realStaging)) {
            throw new RuntimeException("Staging directory does not exist: {$stagingDir}");
        }

        $homeDir = rtrim($allowedTargetRoot ?: $account->homeDirectory(), '/');
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($realStaging, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $pathname = $item->getPathname();
            if (! is_link($pathname)) {
                continue;
            }

            $linkTarget = @readlink($pathname);
            if ($linkTarget === false) {
                $this->quarantineAndAbort($realStaging, $account, $pathname, 'Unreadable symlink target');
            }

            $this->validateResolvedSymlinkTarget($realStaging, $pathname, $linkTarget, $account, $homeDir);
        }
    }

    /**
     * Validate a symlink target against staging and user home boundaries; quarantines staging on escape.
     */
    public function validateResolvedSymlinkTarget(
        string $realStaging,
        string $symlinkPath,
        string $linkTarget,
        CpanelAccount $account,
        ?string $allowedTargetRoot = null
    ): void {
        $homeDir = rtrim($allowedTargetRoot ?: $account->homeDirectory(), '/');

        // Resolve relative link targets against symlink's parent directory.
        $resolvedTarget = str_starts_with($linkTarget, '/')
            ? $linkTarget
            : dirname($symlinkPath).DIRECTORY_SEPARATOR.$linkTarget;

        $canonicalTarget = $this->lexicalCanonicalize(str_replace('\\', '/', $resolvedTarget));
        $realStagingUnix = str_replace('\\', '/', $realStaging);

        $withinStaging = $canonicalTarget === $realStagingUnix || str_starts_with($canonicalTarget, $realStagingUnix.'/');
        $withinHome = $canonicalTarget === $homeDir || str_starts_with($canonicalTarget, $homeDir.'/');

        if (! $withinStaging && ! $withinHome) {
            $this->quarantineAndAbort(
                $realStaging,
                $account,
                $symlinkPath,
                "Symlink [{$symlinkPath}] -> [{$linkTarget}] (resolved [{$canonicalTarget}]) escapes boundary [{$homeDir}]"
            );
        }
    }

    /**
     * Execute a complete safe restore workflow with pre-restore rollback point (FR-5.2, FR-5.3, SEC-3.2).
     */
    public function execute(RestoreRequest $restoreRequest): RestoreRequest
    {
        $account = $restoreRequest->cpanelAccount()->with('whmServer')->firstOrFail();
        $snapshot = $restoreRequest->backupSnapshot()->with('storageRepository')->firstOrFail();
        $server = $account->whmServer;
        $repository = $snapshot->storageRepository;

        if ($snapshot->cpanel_account_id !== $account->id) {
            $this->securityLogger->log(
                action: 'security.cross_account_access_attempt',
                actorType: $restoreRequest->initiated_by_type,
                actorId: (string) $restoreRequest->initiated_by_id,
                severity: 'critical',
                metadata: [
                    'restore_request_id' => $restoreRequest->id,
                    'account_id' => $account->id,
                    'snapshot_account_id' => $snapshot->cpanel_account_id,
                ],
                ipAddress: $restoreRequest->initiated_by_ip,
                writeFail2banLog: true
            );
            throw new RuntimeException('SEC-0.2: Cross-account snapshot restore forbidden.');
        }

        $needsRollback = $restoreRequest->restore_mode === 'in_place';
        if (! $server || ! $repository || ($needsRollback && ! $account->storageRepository)) {
            $message = 'Restore not possible: the server or backup destination was deleted from the panel.';
            $restoreRequest->update(['status' => 'failed', 'error_log' => $message]);
            throw new RuntimeException($message);
        }

        // 1. Validate all target paths strictly within /home/{username}/
        $validatedPaths = [];
        foreach ((array) $restoreRequest->target_paths as $path) {
            $validatedPaths[] = $this->validatePathWithinHome($account, (string) $path);
        }

        $stagingDir = rtrim((string) config('backupserver.restore_staging_root', '/tmp'), '/').'/restore_'.$restoreRequest->id;

        try {
            // 2. Capture pre-restore automatic rollback point before any in-place overwrite (FR-5.3)
            if ($restoreRequest->restore_mode === 'in_place') {
                $restoreRequest->update(['status' => 'rollback_snapshotting']);
                $rollbackSnapshot = $this->captureRollbackPoint($account, $snapshot->engine);
                $restoreRequest->update(['rollback_snapshot_id' => $rollbackSnapshot->id]);
            }

            // 3. Stage restore extraction into 0700 staging directory
            $restoreRequest->update(['status' => 'staging']);
            $env = $snapshot->engine === 'borg'
                ? $this->borgRunner->buildEnv($account, $repository)
                : $this->resticRunner->buildEnv($account, $repository);

            $remoteCmd = $this->buildRemoteSafeRestoreCommand(
                $account,
                $snapshot,
                $restoreRequest,
                $validatedPaths,
                $stagingDir
            );

            $restoreRequest->update(['status' => 'extracting']);
            $res = $this->sshRunner->run($server, $remoteCmd, $env, 3600);

            if ($res['exit_code'] !== 0) {
                throw new RuntimeException("Remote safe restore failed: {$res['stderr']}");
            }

            $restoreRequest->update([
                'status' => 'completed',
                'completed_at' => now(),
                'error_log' => null,
            ]);

            $this->securityLogger->log(
                action: 'restore.completed',
                actorType: $restoreRequest->initiated_by_type,
                actorId: (string) ($restoreRequest->initiated_by_id ?? $account->username),
                severity: 'info',
                metadata: [
                    'restore_request_id' => $restoreRequest->id,
                    'restore_type' => $restoreRequest->restore_type,
                    'restore_mode' => $restoreRequest->restore_mode,
                    'snapshot_id' => $snapshot->short_id,
                    'rollback_snapshot_id' => $restoreRequest->rollback_snapshot_id,
                ],
                ipAddress: $restoreRequest->initiated_by_ip
            );

            return $restoreRequest->fresh();
        } catch (\Throwable $e) {
            $restoreRequest->update([
                'status' => 'failed',
                'error_log' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    protected function captureRollbackPoint(CpanelAccount $account, string $engine): BackupSnapshot
    {
        $server = $account->whmServer;
        $repository = $account->storageRepository;

        $summary = $engine === 'borg'
            ? $this->borgRunner->backup($server, $account, $repository)
            : $this->resticRunner->backup($server, $account, $repository, ['rollback-point']);

        return BackupSnapshot::create([
            'cpanel_account_id' => $account->id,
            'storage_repository_id' => $repository->id,
            'engine' => $engine,
            'restic_snapshot_id' => $summary['snapshot_id'],
            'short_id' => $summary['short_id'],
            'size_bytes' => $summary['size_bytes'],
            'files_new' => $summary['files_new'],
            'files_changed' => $summary['files_changed'],
            'duration_seconds' => $summary['duration_seconds'],
            'status' => 'verified',
            'is_rollback_point' => true,
            'checksum_verified_at' => now(),
            'tags' => ['rollback-point'],
            'snapshot_time' => now(),
        ]);
    }

    /**
     * Build atomic remote restore script that:
     * 1) extracts into 0700 staging dir,
     * 2) scans for symlink escapes outside /home/{username}/,
     * 3) strips setuid/setgid (chmod ug-s),
     * 4) chowns strictly to {username}:{username},
     * 5) restores files or imports single_database transactionally,
     * 6) cleans up staging.
     */
    protected function buildRemoteSafeRestoreCommand(
        CpanelAccount $account,
        BackupSnapshot $snapshot,
        RestoreRequest $request,
        array $validatedPaths,
        string $stagingDir
    ): string {
        $username = $this->sshRunner->assertValidUsername($account->username);
        $homeDir = $account->homeDirectory();

        $includeFlags = implode(' ', array_map(
            fn (string $p): string => '--include '.escapeshellarg($p),
            $validatedPaths
        ));

        $extractCmd = $snapshot->engine === 'borg'
            ? sprintf(
                'cd %s && nice -n 19 ionice -c 3 borg extract ::%s %s',
                escapeshellarg($stagingDir),
                escapeshellarg($snapshot->restic_snapshot_id),
                implode(' ', array_map(fn (string $p): string => escapeshellarg(ltrim($p, '/')), $validatedPaths))
            )
            : sprintf(
                'nice -n 19 ionice -c 3 restic restore %s --target %s %s',
                escapeshellarg($snapshot->restic_snapshot_id),
                escapeshellarg($stagingDir),
                $includeFlags
            );

        // Symlink boundary check via Python/find on remote host before moving any byte into /home/{username}/
        $symlinkScanCmd = sprintf(
            'find %s -type l -exec sh -c %s _ {} +',
            escapeshellarg($stagingDir),
            escapeshellarg('for l in "$@"; do t=$(readlink -f "$l" 2>/dev/null || echo "ESCAPE"); case "$t" in '.$homeDir.'/*|'.$stagingDir.'/*) ;; *) echo "SYMLINK_ESCAPE:$l->$t" >&2; exit 42;; esac; done')
        );

        $stripSetuidCmd = sprintf('chmod -R ug-s %s', escapeshellarg($stagingDir));

        $dbDir = "{$stagingDir}{$homeDir}/.backup_staging/db";

        if ($request->restore_type === 'single_database' && $request->target_database) {
            $dbName = (string) $request->target_database;
            if (! $this->ownsDatabase($account, $dbName)) {
                $this->logTraversalAttempt($account, $dbName, "Database [{$dbName}] is not in the cPanel database list of [{$username}]");
                throw new PathTraversalException("SEC-0.2: Database [{$dbName}] is not owned by [{$username}].");
            }

            return implode(' && ', [
                'umask 077',
                'mkdir -p '.escapeshellarg($stagingDir),
                'chmod 0700 '.escapeshellarg($stagingDir),
                $extractCmd,
                $symlinkScanCmd,
                $this->scopedImportFunction($stagingDir),
                sprintf('bg_import %s %s', escapeshellarg($dbName), escapeshellarg("{$dbDir}/{$dbName}.sql.gz")),
                'rm -rf '.escapeshellarg($stagingDir),
            ]);
        }

        $destination = $request->restore_mode === 'alternate_dir'
            ? $this->validatePathWithinHome($account, $request->alternate_path ?: "{$homeDir}/restored_".now()->format('Ymd_His'))
            : $homeDir;

        $stagedSource = $stagingDir.$homeDir.'/';

        $commands = [
            'umask 077',
            'mkdir -p '.escapeshellarg($stagingDir).' '.escapeshellarg($destination),
            'chmod 0700 '.escapeshellarg($stagingDir),
            $extractCmd,
            $symlinkScanCmd,
            $stripSetuidCmd,
            sprintf('chown -R %s:%s %s', escapeshellarg($username), escapeshellarg($username), escapeshellarg($stagingDir)),
            sprintf('nice -n 19 ionice -c 3 rsync -a --safe-links %s %s/', escapeshellarg($stagedSource), escapeshellarg(rtrim($destination, '/'))),
        ];

        // Full Account Restore also re-imports the account's databases. The list comes from
        // cPanel (synced), never from file names in the home folder, which the client controls.
        if ($request->restore_type === 'full_homedir' && $request->restore_mode === 'in_place') {
            $owned = $this->ownedDatabases($account);
            if ($owned !== []) {
                $commands[] = $this->scopedImportFunction($stagingDir);
                foreach ($owned as $db) {
                    $file = escapeshellarg("{$dbDir}/{$db}.sql.gz");
                    $commands[] = sprintf('{ [ ! -f %s ] || bg_import %s %s; }', $file, escapeshellarg($db), $file);
                }
            }
        }

        $commands[] = 'rm -rf '.escapeshellarg($stagingDir);

        return implode(' && ', $commands);
    }

    /**
     * Databases this cPanel account owns according to cPanel itself (synced from
     * UAPI Mysql::list_databases run as that user).
     *
     * @return list<string>
     */
    public function ownedDatabases(CpanelAccount $account): array
    {
        $prefix = $account->username.'_';
        $names = [];
        foreach ((array) ($account->databases_meta ?? []) as $db) {
            $name = is_array($db) ? (string) ($db['database'] ?? '') : (string) $db;
            if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) && str_starts_with($name, $prefix)) {
                $names[$name] = true;
            }
        }

        return array_keys($names);
    }

    public function ownsDatabase(CpanelAccount $account, string $database): bool
    {
        return in_array($database, $this->ownedDatabases($account), true);
    }

    /**
     * Shell function `bg_import DB FILE` that imports a dump as a throw-away MySQL user
     * allowed into that one database only. The dump comes from the client's own home
     * folder, so it must never run as MySQL root: `USE other_db` or a GRANT inside it
     * would then reach other clients. The password is generated on the server and
     * never appears in a process list.
     */
    private function scopedImportFunction(string $stagingDir): string
    {
        $cnf = escapeshellarg(rtrim($stagingDir, '/').'/.bg-import.cnf');

        $function = <<<'SH'
bg_import() { bg_db="$1"; bg_file="$2"; bg_u="bgr_$(head -c 6 /dev/urandom | od -An -tx1 | tr -d ' \n')"; bg_p="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"; bg_grant=$(printf '%s' "$bg_db" | sed 's/_/\\_/g'); printf "CREATE USER '%s'@'localhost' IDENTIFIED BY '%s';\nGRANT ALL PRIVILEGES ON \`%s\`.* TO '%s'@'localhost';\n" "$bg_u" "$bg_p" "$bg_grant" "$bg_u" | mysql || return 1; printf '[client]\nuser=%s\npassword=%s\nhost=localhost\n' "$bg_u" "$bg_p" > __CNF__; ( set -o pipefail; gzip -dc "$bg_file" | nice -n 19 ionice -c 3 mysql --defaults-file=__CNF__ "$bg_db" ); bg_rc=$?; rm -f __CNF__; printf "DROP USER '%s'@'localhost';\n" "$bg_u" | mysql; return $bg_rc; }
SH;

        return str_replace('__CNF__', $cnf, $function);
    }

    private function quarantineAndAbort(string $stagingDir, CpanelAccount $account, string $symlinkPath, string $reason): never
    {
        // Remove staging directory immediately to prevent symlink race / traversal exploitation.
        $this->removeDirectoryRecursively($stagingDir);

        $this->securityLogger->log(
            action: 'restore.path_traversal_attempt',
            actorType: 'sso_client',
            actorId: $account->username,
            severity: 'critical',
            metadata: [
                'cpanel_account_id' => $account->id,
                'symlink' => $symlinkPath,
                'reason' => $reason,
            ],
            writeFail2banLog: true
        );

        throw new SymlinkEscapeException("SEC-3.2 Symlink escape aborted restore: {$reason}");
    }

    private function logTraversalAttempt(CpanelAccount $account, string $path, string $reason): void
    {
        $this->securityLogger->log(
            action: 'restore.path_traversal_attempt',
            actorType: 'sso_client',
            actorId: $account->username,
            severity: 'critical',
            metadata: [
                'cpanel_account_id' => $account->id,
                'attempted_path' => $path,
                'reason' => $reason,
            ],
            writeFail2banLog: true
        );
    }

    private function lexicalCanonicalize(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
            } else {
                $parts[] = $segment;
            }
        }

        return '/'.implode('/', $parts);
    }

    private function removeDirectoryRecursively(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            if ($file->isLink() || $file->isFile()) {
                @unlink($file->getPathname());
            } elseif ($file->isDir()) {
                @rmdir($file->getPathname());
            }
        }
        @rmdir($dir);
    }
}
