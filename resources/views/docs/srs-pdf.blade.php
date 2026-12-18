<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>SRS - Laravel Multi-Server cPanel &amp; Restic/Borg Backup Dashboard</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1e293b; line-height: 1.45; margin: 24px; }
        h1 { font-size: 18px; color: #0f172a; border-bottom: 2px solid #0284c7; padding-bottom: 6px; margin-bottom: 6px; }
        h2 { font-size: 13px; color: #0369a1; margin-top: 16px; margin-bottom: 6px; border-bottom: 1px solid #cbd5e1; padding-bottom: 3px; }
        h3 { font-size: 11px; color: #0f172a; margin-top: 10px; margin-bottom: 4px; }
        .meta { font-size: 9.5px; color: #475569; margin-bottom: 12px; }
        .mandate { background: #fef2f2; border-left: 4px solid #dc2626; padding: 10px 12px; margin: 10px 0; font-size: 10px; }
        .mandate strong { color: #991b1b; }
        table { width: 100%; border-collapse: collapse; margin: 8px 0 12px; font-size: 9.5px; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: left; vertical-align: top; }
        th { background: #f1f5f9; color: #0f172a; font-weight: bold; }
        code { font-family: DejaVu Sans Mono, monospace; background: #f1f5f9; padding: 1px 3px; border-radius: 2px; font-size: 9px; }
        ul, ol { margin: 4px 0 8px 18px; padding: 0; }
        li { margin-bottom: 3px; }
        .footer { margin-top: 20px; font-size: 8.5px; color: #64748b; border-top: 1px solid #e2e8f0; padding-top: 6px; text-align: center; }
    </style>
</head>
<body>
    <h1>Software Requirements Specification (SRS)<br>Laravel Multi-Server cPanel &amp; Restic/Borg Backup Dashboard</h1>
    <div class="meta">
        <strong>Document Version:</strong> 1.2 &nbsp;|&nbsp;
        <strong>Generated:</strong> {{ now()->format('Y-m-d H:i') }} UTC<br>
        <strong>Target Stack:</strong> PHP 8.2/8.3+, Laravel 11.x, Redis (Horizon), MySQL 8.0 / PostgreSQL 16, Restic 0.16+ / BorgBackup 1.2+, WHM/cPanel UAPI &amp; WHM API v1
    </div>

    <div class="mandate">
        <strong>CRITICAL DEVELOPER MANDATE — ZERO DATA LOSS, FULL DATA INTEGRITY &amp; ZERO DOWNTIME/IMPACT</strong>
        <ol>
            <li><strong>Full Data Integrity &amp; Zero Data Loss:</strong> Atomic consistency, cryptographic checksum verification (Restic SHA-256 / Borg BLAKE2b + AES-256), pre-restore automatic safety snapshots ("rollback points"), and transactional database imports.</li>
            <li><strong>Zero Downtime &amp; Zero Impact on Live cPanel Users:</strong> Strictly asynchronous execution without locking live websites or restarting services. Non-blocking DB snapshots (<code>mysqldump --single-transaction --quick</code>), filesystem reads under <code>ionice -c 3</code> and <code>nice -n 19</code>.</li>
            <li><strong>Engine &amp; Hardening Baseline:</strong> Restic or BorgBackup executed exclusively via an unprivileged non-root runner (<code>backup-runner</code>), enforcing symlink-protected restores and AES-256 encryption at rest and in transit.</li>
            <li><strong>Existing Backup Isolation:</strong> Per-server <code>isolated_repo_prefix</code> and repository <code>base_path</code> ensure existing cPanel backups on shared backup servers are never disturbed.</li>
        </ol>
    </div>

    <h2>1. System Overview &amp; Architecture</h2>
    <ul>
        <li><strong>Control Plane (Laravel Web &amp; API):</strong> Administrative NOC dashboard for WHM server onboarding, backup policy scheduling, retention rules, immutable audit logging, and real-time job telemetry.</li>
        <li><strong>Queue &amp; Worker Plane (Laravel Horizon + Redis):</strong> Asynchronous pipelines (<code>backups-high</code>, <code>backups-default</code>, <code>maintenance</code>) with <code>WithoutOverlapping</code> and Redis <code>Funnel</code> concurrency throttling (max 2 concurrent backups per server, load threshold backoff).</li>
        <li><strong>Storage &amp; Deduplication Layer (Restic / Borg + S3 / Isolated SSH):</strong> Content-defined chunking, client-side AES-256 encryption, and 7-day rolling retention pruning.</li>
        <li><strong>Client Self-Service Restore Portal (Zero-Trust SSO):</strong> Ephemeral HMAC-signed, 60-second IP-bound JWT entry point launched from cPanel.</li>
    </ul>

    <h2>2. Database Schema Blueprint</h2>
    <table>
        <thead>
            <tr><th>Table Name</th><th>Key Columns &amp; Types</th><th>Constraints &amp; Notes</th></tr>
        </thead>
        <tbody>
            <tr>
                <td><code>whm_servers</code></td>
                <td>id (ULID), name, hostname, ssh_port, whm_port, whm_username, encrypted_whm_token, encrypted_ssh_private_key, ssh_runner_user, allowed_ip_cidr, status, backup_engine, isolated_repo_prefix, account_size_limit_mb, enforce_size_limit</td>
                <td>Credentials cast via Laravel <code>encrypted</code>. Unique hostname. Non-root runner enforced.</td>
            </tr>
            <tr>
                <td><code>storage_repositories</code></td>
                <td>id (ULID), name, driver (s3, b2, wasabi, minio, local_ssh), bucket, endpoint, base_path, encrypted_access_key, encrypted_secret_key, encrypted_restic_password, retention_policy (json)</td>
                <td>Holds <code>keep_within_days: 7</code>, <code>keep_daily</code>, <code>keep_weekly</code>, <code>keep_monthly</code>.</td>
            </tr>
            <tr>
                <td><code>cpanel_accounts</code></td>
                <td>id (ULID), whm_server_id, username, domain, disk_used_mb, disk_limit_mb, is_suspended, is_excluded_by_size, exclusion_reason, allow_oversize_override, encrypted_repo_password, last_backup_at</td>
                <td>Unique composite <code>(whm_server_id, username)</code>. Soft deletes for orphaned accounts.</td>
            </tr>
            <tr>
                <td><code>backup_snapshots</code></td>
                <td>id (ULID), cpanel_account_id, storage_repository_id, engine, restic_snapshot_id, short_id, size_bytes, files_new, files_changed, duration_seconds, status, is_rollback_point, domain_manifest, database_manifest, snapshot_time</td>
                <td>Indexed on <code>(cpanel_account_id, snapshot_time)</code>.</td>
            </tr>
            <tr>
                <td><code>restore_requests</code></td>
                <td>id (ULID), cpanel_account_id, backup_snapshot_id, rollback_snapshot_id, initiated_by_ip, sso_jti (uuid unique), restore_type, restore_mode, target_paths (json), status</td>
                <td>Tracks JetBackup-style restores and automatic pre-restore rollback points.</td>
            </tr>
            <tr>
                <td><code>audit_logs</code></td>
                <td>id (ULID), actor_type, actor_id, action, severity, ip_address, user_agent, metadata (json), created_at</td>
                <td>Append-only immutable security log (updates &amp; deletes blocked at model layer).</td>
            </tr>
        </tbody>
    </table>

    <h2>3. Functional Requirements Summary</h2>
    <ul>
        <li><strong>FR-1 Multi-Server WHM Management:</strong> TLS-verified WHM API v1 (<code>listaccts</code>, <code>version</code>, UAPI <code>DomainInfo</code> &amp; <code>Mysql</code>), 5-minute <code>ServerHealthCheckJob</code>, 6-hour <code>SyncWhmAccountsJob</code>.</li>
        <li><strong>FR-2 20GB Account Size Rule (per WHM server):</strong> <code>size_filter_mode</code> selects which accounts are backed up against <code>account_size_limit_mb</code> (default 20480 MB = 20 GB): <code>min</code> = only accounts strictly larger than the size (<strong>default for newly added servers</strong>, reason <code>BELOW_MINIMUM_SIZE_THRESHOLD</code> for skipped ones), <code>max</code> = only accounts up to the size (v1.1 behaviour, reason <code>EXCEEDS_20GB_QUOTA_THRESHOLD</code>), <code>all</code> = every account. Enforced at sync, dispatch, and pre-backup worker guard; super-admin override requires logged justification.</li>
        <li><strong>FR-3 Queue Topology &amp; Load Throttling:</strong> <code>backups-high</code> (&lt;30s SLA), <code>backups-default</code>, <code>maintenance</code>; max 2 concurrent backups per WHM server; 180s backoff when 1-minute load exceeds threshold (default 4.0).</li>
        <li><strong>FR-4 Incremental Backup &amp; 7-Day Retention:</strong> Pre-backup atomic DB staging (<code>0700</code>), Restic <code>--json</code> / Borg <code>--json --compression zstd,3</code>, integrity verification, daily <code>backup:prune-7day-retention</code> aborting if &lt;1 verified snapshot exists.</li>
        <li><strong>FR-5 JetBackup-Style Self-Service Restore Portal:</strong> Four modules: Add-on Domains, Per-Domain Files, File Manager Browser (<code>restic ls --json</code>), and Separate Databases, with automatic pre-restore rollback snapshots.</li>
        <li><strong>FR-6 Credentials-Only Onboarding:</strong> Admin enters only WHM URL + root username/password, and for a destination only server IP + root login + folder path. <code>ProvisionWhmServerJob</code> / <code>ProvisionBackupVaultJob</code> then, over SSH: create <code>backup-runner</code> with an RSA-4096 key and a single sudo rule (<code>/usr/local/sbin/backupguard-run</code>), install Restic, create a WHM API token via <code>whmapi1 api_token_create</code>, detect IPs and CPU cores (load threshold = 80% of cores), link the WHM server to each destination (vault key + ssh_config), install the cPanel plugin, then wipe the stored root password.</li>
        <li><strong>FR-7 Destinations &amp; Backup Job:</strong> A destination is <code>host:path</code>; backups go to <code>{path}/backupguard/{isolated_repo_prefix}/accounts/{user}</code> and nothing else in that path is touched. Per WHM server the admin picks a destination + size rule and clicks <em>Start Backups</em>: first run is queued immediately, then <code>backup:dispatch-scheduled</code> runs daily at 02:00 as a chain <code>SyncWhmAccountsJob → DispatchServerBackupsJob</code>, so accounts created since the last run are included automatically. <code>backup:prune-7day-retention</code> (04:30) runs <code>restic forget --keep-within 7d --prune</code>, deleting backups older than 7 days.</li>
        <li><strong>FR-8 cPanel "Backup &amp; Restore" Icon:</strong> Installed in the Jupiter theme (Files group) via <code>install_plugin</code>. The page <code>backupguard/index.live.pl</code> calls the root-only AdminBin module <code>BackupGuard/Sso</code>, which takes the caller username from cPanel, signs the request with the per-server secret in <code>/etc/backupguard/sso.json</code> (0600 root), and redirects the client to the 60-second SSO launch URL of the FR-5 portal.</li>
    </ul>

    <h2>4. Strict Security Hardening Protocols</h2>
    <ul>
        <li><strong>SEC-0 Isolation:</strong> Dedicated per-account Restic/Borg repository paths and encryption keys; Eloquent/Policy scopes (<code>SnapshotPolicy</code>, <code>RestoreRequestPolicy</code>) blocking cross-account access with immediate session revocation. Each account record is pinned to the real cPanel account (UUID and creation date from <code>/var/cpanel/users</code> and <code>listaccts</code>): when a terminated account's username is reused, the portal refuses the new owner and the next sync archives the old record, and new accounts get a repository folder that includes their record id. Database restores import only databases cPanel lists for the account, through a temporary MySQL user granted on that one database, never as MySQL root.</li>
        <li><strong>SEC-1 Cryptographic Isolation:</strong> Laravel AES-256 attribute encryption + client-side AES-256 repository encryption; secrets passed only through the encrypted SSH stdin stream to <code>backupguard-run</code>, which exports them as <code>RESTIC_*</code>/<code>AWS_*</code>/<code>BORG_*</code> environment variables (never CLI flags or <code>/proc/&lt;pid&gt;/cmdline</code>).</li>
        <li><strong>SEC-2 Network &amp; Fail2ban:</strong> Admin panel and login page open only from whitelisted IPs, managed on the IP Whitelist page or with <code>php artisan admin:allow-ip</code> (plus <code>ADMIN_ALLOWED_CIDRS</code>); an admin cannot remove the entry they are connected through. <code>EnforceAdminIpWhitelist</code>, <code>EnforceWhmServerIp</code>, structured JSON alerts to <code>storage/logs/security.log</code> monitored by Fail2ban jail <code>laravel-backup-guard</code> (5 failures / 10m = 24h ban).</li>
        <li><strong>SEC-3 Symlink-Protected Restores:</strong> Unprivileged <code>backup-runner</code>, canonical path validation inside <code>/home/{username}/</code>, recursive symlink escape scan &amp; quarantine, <code>chmod ug-s</code>, strict <code>chown</code>.</li>
        <li><strong>SEC-4 Zero-Trust SSO:</strong> HMAC-SHA256 launch signing, 60-second IP-bound JWTs, atomic Redis <code>SETNX</code> replay protection, 30-minute <code>HttpOnly; SameSite=Strict</code> pinned session.</li>
    </ul>

    <div class="footer">
        BackupGuard SRS v1.2 — Implementation-Ready Specification &amp; Audit Reference
    </div>
</body>
</html>
