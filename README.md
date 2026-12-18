# BackupGuard — Laravel Multi-Server cPanel & Restic/Borg Backup Dashboard

Enterprise multi-server cPanel/WHM backup orchestration platform built on **Laravel 11**, **Redis + Laravel Horizon**, **Restic / BorgBackup**, and **Zero-Trust SSO** with JetBackup-style self-service restores.

## Key Capabilities & Hardening Baseline
- **Zero Downtime & Zero Impact**: Asynchronous queue pipelines (`backups-high`, `backups-default`, `maintenance`), non-blocking database dumps (`mysqldump --single-transaction --quick`), and I/O/CPU-throttled filesystem reads (`nice -n 19 ionice -c 3`).
- **Existing Backup Isolation**: Every WHM server uses an `isolated_repo_prefix` and every repository uses a dedicated `base_path`, ensuring existing cPanel backups on shared backup servers are never disturbed.
- **>20 GB Account Filtering Engine (FR-2)**: Accounts exceeding `20480 MB` (configurable per server with `enforce_size_limit` toggle and super-admin audited overrides) are automatically excluded at sync, scheduler, and pre-backup guard stages.
- **Strict 7-Day Rolling Retention (FR-4.3)**: Daily pruning (`backup:prune-7day-retention`) automatically aborts if fewer than 1 verified snapshot exists within the last 7 days.
- **JetBackup-Style Self-Service Restore Portal (FR-5.2)**:
  1. Add-on Domains
  2. Per-Domain Files
  3. Interactive File Manager Browser (`restic ls --json`)
  4. Separate Databases (`.sql.gz` transactional import)
  5. Automatic Pre-Restore Rollback Point before any in-place overwrite.
- **Security Hardening**:
  - AES-256 encrypted DB credentials + hidden serialization + per-account Restic/Borg keys
  - Ephemeral `Process $env` secret injection (zero CLI credential leaks)
  - Symlink-protected, canonical-path-validated restores (`chmod ug-s`, strict `chown`)
  - Single-use 60s IP-bound JWT SSO with atomic Redis `SETNX` replay protection
  - `ADMIN_ALLOWED_CIDRS` & `whm_servers.allowed_ip_cidr` IP whitelisting
  - Fail2ban JSON security feed (`storage/logs/security.log`) + templates in `deploy/fail2ban/`

## Quick Start (Local)
```bash
composer install
npm install && npm run build
php artisan migrate --seed
php artisan docs:generate-srs-pdf
php artisan test
php artisan serve
```

Default seeded Super Admin (for local verification — change immediately in production):
- **Email:** `admin@backupserver.local`
- **Password:** `BackupGuard#2026!`

## Production Deployment Artifacts
- SRS Specification PDF: `docs/SRS-Laravel-BackupServer.pdf`
- Fail2ban filter & jail: `deploy/fail2ban/`
- Non-root `backup-runner` sudoers: `deploy/ssh/backup-runner-sudoers`
- cPanel "Backup & Restore" plugin (auto-installed): `deploy/cpanel-plugin/`
