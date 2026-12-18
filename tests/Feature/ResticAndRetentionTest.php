<?php

namespace Tests\Feature;

use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Models\WhmServer;
use App\Services\Backup\ResticProcessRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResticAndRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_restic_ndjson_summary_is_parsed_accurately(): void
    {
        $ndjson = implode("\n", [
            json_encode(['message_type' => 'status', 'percent_done' => 0.5]),
            json_encode([
                'message_type' => 'summary',
                'files_new' => 14,
                'files_changed' => 7,
                'total_bytes_processed' => 10485760,
                'snapshot_id' => str_repeat('a', 64),
            ]),
        ]);

        $parsed = app(ResticProcessRunner::class)->parseNdjsonSummary($ndjson);

        $this->assertSame(str_repeat('a', 64), $parsed['snapshot_id']);
        $this->assertSame('aaaaaaaa', $parsed['short_id']);
        $this->assertSame(10485760, $parsed['size_bytes']);
        $this->assertSame(14, $parsed['files_new']);
        $this->assertSame(7, $parsed['files_changed']);
    }

    public function test_per_account_repository_isolation_and_ephemeral_env_injection(): void
    {
        $repo = StorageRepository::create([
            'name' => 'Shared Backup Server',
            'driver' => 'local_ssh',
            'bucket' => '/backup-vault',
            'region' => 'local',
            'base_path' => 'laravel-dashboard-isolated',
            'ssh_host' => '10.20.30.50',
            'ssh_port' => 22,
            'ssh_username' => 'backup-runner',
            'encrypted_restic_password' => 'master-secret-999',
            'retention_policy' => ['keep_within_days' => 7],
        ]);

        $server = WhmServer::create([
            'name' => 'WHM 01',
            'hostname' => 'whm01.test',
            'ssh_port' => 22,
            'whm_port' => 2087,
            'whm_username' => 'root',
            'encrypted_whm_token' => 'tok',
            'encrypted_ssh_private_key' => 'key',
            'ssh_runner_user' => 'backup-runner',
            'allowed_ip_cidr' => '127.0.0.1/32',
            'status' => 'active',
            'backup_engine' => 'restic',
            'isolated_repo_prefix' => 'servers/whm01',
        ]);

        $account = CpanelAccount::create([
            'whm_server_id' => $server->id,
            'storage_repository_id' => $repo->id,
            'username' => 'tenant1',
            'domain' => 'tenant1.com',
            'encrypted_repo_password' => 'tenant1-unique-aes256-key',
        ]);

        $env = app(ResticProcessRunner::class)->buildEnv($account, $repo);

        $this->assertSame('sftp:backup-runner@10.20.30.50:/backup-vault/laravel-dashboard-isolated/servers/whm01/accounts/tenant1-'.strtolower($account->id), $env['RESTIC_REPOSITORY']);
        $this->assertSame('ssh://backup-runner@10.20.30.50:22/backup-vault/laravel-dashboard-isolated/servers/whm01/accounts/tenant1-'.strtolower($account->id), $repo->accountRepositoryUri($account, 'borg'));
        $this->assertSame('tenant1-unique-aes256-key', $env['RESTIC_PASSWORD']);
    }

    public function test_seven_day_retention_prune_aborts_if_no_verified_snapshot_exists(): void
    {
        $repo = StorageRepository::create([
            'name' => 'S3 Vault',
            'driver' => 's3',
            'bucket' => 'bkt',
            'region' => 'us-east-1',
            'base_path' => 'isolated',
            'encrypted_restic_password' => 'secret-passphrase-1234',
            'retention_policy' => ['keep_within_days' => 7],
        ]);

        $server = WhmServer::create([
            'name' => 'WHM 01',
            'hostname' => 'whm01.test',
            'ssh_port' => 22,
            'whm_port' => 2087,
            'whm_username' => 'root',
            'encrypted_whm_token' => 'tok',
            'encrypted_ssh_private_key' => 'key',
            'ssh_runner_user' => 'backup-runner',
            'allowed_ip_cidr' => '127.0.0.1/32',
            'status' => 'active',
            'backup_engine' => 'restic',
            'isolated_repo_prefix' => 'servers/whm01',
        ]);

        $account = CpanelAccount::create([
            'whm_server_id' => $server->id,
            'storage_repository_id' => $repo->id,
            'username' => 'safeuser',
            'domain' => 'safe.com',
        ]);

        // Only a failed snapshot exists; zero verified snapshots in last 7 days
        BackupSnapshot::create([
            'cpanel_account_id' => $account->id,
            'storage_repository_id' => $repo->id,
            'engine' => 'restic',
            'restic_snapshot_id' => str_repeat('f', 64),
            'short_id' => 'ffffffff',
            'status' => 'failed',
            'snapshot_time' => now()->subDay(),
        ]);

        $result = app(ResticProcessRunner::class)->pruneRetention($server, $account, $repo);

        $this->assertTrue($result['aborted']);
        $this->assertStringContainsString('Safety guard triggered', $result['reason']);
    }
}
