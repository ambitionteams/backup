<?php

namespace Database\Seeders;

use App\Models\AuditLog;
use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Models\User;
use App\Models\WhmServer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::updateOrCreate(
            ['email' => 'admin@backupserver.local'],
            [
                'name' => 'Lead NOC Administrator',
                'password' => Hash::make('BackupGuard#2026!'),
                'role' => 'super_admin',
                'is_active' => true,
            ]
        );

        $repoS3 = StorageRepository::firstOrCreate(
            ['name' => 'Primary Wasabi S3 Vault'],
            [
                'driver' => 'wasabi',
                'bucket' => 'noc-cpanel-backups-prod',
                'endpoint' => 's3.ap-southeast-1.wasabisys.com',
                'region' => 'ap-southeast-1',
                'base_path' => 'isolated-whm-dashboard',
                'encrypted_access_key' => 'AKIA-DEMO-ACCESS-KEY',
                'encrypted_secret_key' => 'SECRET-DEMO-KEY-REPLACED-IN-PROD',
                'encrypted_restic_password' => 'restic-master-aes256-key-2026',
                'retention_policy' => [
                    'keep_within_days' => 7,
                    'keep_daily' => 7,
                    'keep_weekly' => 4,
                    'keep_monthly' => 3,
                ],
                'is_default' => true,
                'is_active' => true,
            ]
        );

        $repoLocal = StorageRepository::firstOrCreate(
            ['name' => 'Dedicated Backup Server (Isolated SSH Path)'],
            [
                'driver' => 'local_ssh',
                'bucket' => '/backup-vault',
                'region' => 'local',
                'base_path' => 'laravel-dashboard-isolated',
                'ssh_host' => '10.20.30.50',
                'ssh_port' => 22,
                'ssh_username' => 'backup-runner',
                'encrypted_restic_password' => 'local-ssh-aes256-key-2026',
                'retention_policy' => [
                    'keep_within_days' => 7,
                    'keep_daily' => 7,
                    'keep_weekly' => 4,
                    'keep_monthly' => 3,
                ],
                'is_default' => false,
                'is_active' => true,
            ]
        );

        $server1 = WhmServer::firstOrCreate(
            ['hostname' => 'whm01.cluster.example.com'],
            [
                'name' => 'WHM Production Node 01',
                'ssh_port' => 22,
                'whm_port' => 2087,
                'whm_username' => 'root',
                'encrypted_whm_token' => 'WHM-TOKEN-DEMO-01',
                'encrypted_ssh_private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nDEMO-KEY-DO-NOT-USE-IN-PROD\n-----END OPENSSH PRIVATE KEY-----",
                'ssh_runner_user' => 'backup-runner',
                'allowed_ip_cidr' => '127.0.0.1/32,10.0.0.0/8',
                'status' => 'active',
                'backup_engine' => 'restic',
                'isolated_repo_prefix' => 'servers/whm01',
                'max_load_threshold' => 4.00,
                'max_concurrent_backups' => 2,
                'account_size_limit_mb' => 20480,
                'enforce_size_limit' => true,
                'restic_version' => 'restic 0.17.1 compiled with go1.23.0',
                'borg_version' => 'borg 1.2.8',
                'last_load_avg' => 1.18,
                'last_synced_at' => now()->subMinutes(14),
                'last_health_check_at' => now()->subMinutes(2),
            ]
        );

        $server2 = WhmServer::firstOrCreate(
            ['hostname' => 'whm02.cluster.example.com'],
            [
                'name' => 'WHM Production Node 02 (Borg)',
                'ssh_port' => 22,
                'whm_port' => 2087,
                'whm_username' => 'root',
                'encrypted_whm_token' => 'WHM-TOKEN-DEMO-02',
                'encrypted_ssh_private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nDEMO-KEY-02-DO-NOT-USE-IN-PROD\n-----END OPENSSH PRIVATE KEY-----",
                'ssh_runner_user' => 'backup-runner',
                'allowed_ip_cidr' => '127.0.0.1/32,10.0.0.0/8',
                'status' => 'active',
                'backup_engine' => 'borg',
                'isolated_repo_prefix' => 'servers/whm02',
                'max_load_threshold' => 4.00,
                'max_concurrent_backups' => 2,
                'account_size_limit_mb' => 20480,
                'enforce_size_limit' => true,
                'restic_version' => 'restic 0.17.1',
                'borg_version' => 'borg 1.2.8',
                'last_load_avg' => 0.84,
                'last_synced_at' => now()->subMinutes(35),
                'last_health_check_at' => now()->subMinutes(3),
            ]
        );

        $acct1 = CpanelAccount::firstOrCreate(
            ['whm_server_id' => $server1->id, 'username' => 'acmecorp'],
            [
                'storage_repository_id' => $repoS3->id,
                'domain' => 'acmecorp.com',
                'email' => 'ops@acmecorp.com',
                'partition' => 'home',
                'uid' => 1004,
                'gid' => 1004,
                'disk_used_mb' => 4820,
                'disk_limit_mb' => 20480,
                'is_suspended' => false,
                'is_excluded_by_size' => false,
                'encrypted_repo_password' => Str::random(32),
                'addon_domains' => [
                    ['domain' => 'shop.acmecorp.com', 'documentroot' => '/home/acmecorp/shop.acmecorp.com', 'subdomain' => 'shop.acmecorp.com'],
                    ['domain' => 'blog-acme.net', 'documentroot' => '/home/acmecorp/blog-acme.net', 'subdomain' => 'blogacme.acmecorp.com'],
                ],
                'databases_meta' => [
                    ['database' => 'acmecorp_wp', 'disk_usage' => 145000000],
                    ['database' => 'acmecorp_shop', 'disk_usage' => 88400000],
                ],
                'last_backup_at' => now()->subHours(4),
                'last_backup_status' => 'verified',
            ]
        );

        CpanelAccount::firstOrCreate(
            ['whm_server_id' => $server1->id, 'username' => 'megamedia'],
            [
                'storage_repository_id' => $repoS3->id,
                'domain' => 'megamedia.io',
                'email' => 'admin@megamedia.io',
                'partition' => 'home',
                'uid' => 1009,
                'gid' => 1009,
                'disk_used_mb' => 28640, // > 20 GB (20480 MB)
                'disk_limit_mb' => 51200,
                'is_suspended' => false,
                'is_excluded_by_size' => true,
                'exclusion_reason' => 'EXCEEDS_20GB_QUOTA_THRESHOLD',
                'allow_oversize_override' => false,
                'encrypted_repo_password' => Str::random(32),
                'addon_domains' => [],
                'databases_meta' => [['database' => 'megamedia_cms', 'disk_usage' => 420000000]],
            ]
        );

        CpanelAccount::firstOrCreate(
            ['whm_server_id' => $server2->id, 'username' => 'finledger'],
            [
                'storage_repository_id' => $repoLocal->id,
                'domain' => 'finledger.org',
                'email' => 'tech@finledger.org',
                'partition' => 'home',
                'uid' => 1015,
                'gid' => 1015,
                'disk_used_mb' => 23100, // > 20 GB with explicit override
                'disk_limit_mb' => 30720,
                'is_suspended' => false,
                'is_excluded_by_size' => true,
                'exclusion_reason' => 'EXCEEDS_20GB_QUOTA_THRESHOLD',
                'allow_oversize_override' => true,
                'oversize_override_reason' => 'Approved enterprise SLA exception ticket #INC-4092',
                'oversize_override_by' => $admin->email,
                'encrypted_repo_password' => Str::random(32),
                'addon_domains' => [
                    ['domain' => 'portal.finledger.org', 'documentroot' => '/home/finledger/portal.finledger.org', 'subdomain' => 'portal.finledger.org'],
                ],
                'databases_meta' => [['database' => 'finledger_core', 'disk_usage' => 310000000]],
                'last_backup_at' => now()->subHours(7),
                'last_backup_status' => 'verified',
            ]
        );

        for ($day = 0; $day < 3; $day++) {
            $hash = hash('sha256', "acme-snapshot-day-{$day}");
            BackupSnapshot::firstOrCreate(
                ['restic_snapshot_id' => $hash],
                [
                    'cpanel_account_id' => $acct1->id,
                    'storage_repository_id' => $repoS3->id,
                    'engine' => 'restic',
                    'short_id' => substr($hash, 0, 8),
                    'size_bytes' => 5054136320 - ($day * 104857600),
                    'files_new' => 124 - ($day * 20),
                    'files_changed' => 310 + ($day * 15),
                    'duration_seconds' => 42 + $day,
                    'status' => 'verified',
                    'is_rollback_point' => false,
                    'checksum_verified_at' => now()->subDays($day)->addMinutes(5),
                    'domain_manifest' => $acct1->addon_domains,
                    'database_manifest' => $acct1->databases_meta,
                    'tags' => ['server:whm01.cluster.example.com', 'user:acmecorp', 'domain:acmecorp.com'],
                    'snapshot_time' => now()->subDays($day),
                ]
            );
        }

        if (AuditLog::count() === 0) {
            AuditLog::create([
                'actor_type' => 'system',
                'actor_id' => 'DatabaseSeeder',
                'action' => 'system.initialized',
                'severity' => 'info',
                'ip_address' => '127.0.0.1',
                'metadata' => ['note' => 'Initial SRS control plane seed completed'],
                'created_at' => now(),
            ]);
        }
    }
}
