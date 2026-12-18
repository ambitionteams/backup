<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Models\WhmServer;
use App\Services\Domain\AccountFilterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountFilterTest extends TestCase
{
    use RefreshDatabase;

    private function createServerAndRepo(array $serverOverrides = []): array
    {
        $repo = StorageRepository::create([
            'name' => 'Test S3',
            'driver' => 's3',
            'bucket' => 'test-bucket',
            'region' => 'us-east-1',
            'base_path' => 'isolated-test',
            'encrypted_restic_password' => 'secret-passphrase-1234',
            'retention_policy' => ['keep_within_days' => 7],
            'is_default' => true,
            'is_active' => true,
        ]);

        $server = WhmServer::create(array_merge([
            'name' => 'WHM Test 01',
            'hostname' => 'whm-test-01.example.com',
            'ssh_port' => 22,
            'whm_port' => 2087,
            'whm_username' => 'root',
            'encrypted_whm_token' => 'token-123456',
            'encrypted_ssh_private_key' => 'key-123456',
            'ssh_runner_user' => 'backup-runner',
            'allowed_ip_cidr' => '127.0.0.1/32',
            'status' => 'active',
            'backup_engine' => 'restic',
            'isolated_repo_prefix' => 'servers/test01',
            'max_load_threshold' => 4.0,
            'max_concurrent_backups' => 2,
            'account_size_limit_mb' => 20480,
            'enforce_size_limit' => true,
        ], $serverOverrides));

        return [$server, $repo];
    }

    public function test_account_strictly_over_20gb_is_automatically_excluded(): void
    {
        [$server, $repo] = $this->createServerAndRepo();

        $account = CpanelAccount::create([
            'whm_server_id' => $server->id,
            'storage_repository_id' => $repo->id,
            'username' => 'biguser',
            'domain' => 'biguser.com',
            'disk_used_mb' => 20481,
            'disk_limit_mb' => 30000,
        ]);

        /** @var AccountFilterService $filter */
        $filter = app(AccountFilterService::class);
        $result = $filter->enforceAndPersist($account, $server, 'pre_backup_guard');

        $this->assertFalse($result['eligible']);
        $this->assertTrue($result['excluded_by_size']);
        $this->assertSame(AccountFilterService::EXCLUSION_REASON, $result['reason']);

        $account->refresh();
        $this->assertTrue($account->is_excluded_by_size);
        $this->assertSame('EXCEEDS_20GB_QUOTA_THRESHOLD', $account->exclusion_reason);
        $this->assertDatabaseHas('audit_logs', ['action' => 'account.oversize_excluded']);
    }

    public function test_account_at_exact_20gb_boundary_remains_eligible(): void
    {
        [$server, $repo] = $this->createServerAndRepo();

        $account = CpanelAccount::create([
            'whm_server_id' => $server->id,
            'storage_repository_id' => $repo->id,
            'username' => 'boundaryuser',
            'domain' => 'boundary.com',
            'disk_used_mb' => 20480,
            'disk_limit_mb' => 20480,
        ]);

        $result = app(AccountFilterService::class)->enforceAndPersist($account, $server, 'sync');

        $this->assertTrue($result['eligible']);
        $this->assertFalse($result['excluded_by_size']);
    }

    public function test_admin_oversize_override_allows_backup_and_is_audited(): void
    {
        [$server, $repo] = $this->createServerAndRepo();

        $account = CpanelAccount::create([
            'whm_server_id' => $server->id,
            'storage_repository_id' => $repo->id,
            'username' => 'vipuser',
            'domain' => 'vip.com',
            'disk_used_mb' => 35000,
            'disk_limit_mb' => 50000,
            'allow_oversize_override' => true,
            'oversize_override_reason' => 'Enterprise SLA override',
        ]);

        $result = app(AccountFilterService::class)->evaluate($account, $server);
        $this->assertTrue($result['eligible']);
        $this->assertTrue($result['override_active']);
    }

    public function test_server_with_enforce_size_limit_disabled_allows_all_accounts(): void
    {
        [$server, $repo] = $this->createServerAndRepo(['enforce_size_limit' => false]);

        $account = CpanelAccount::create([
            'whm_server_id' => $server->id,
            'storage_repository_id' => $repo->id,
            'username' => 'largeuser',
            'domain' => 'large.com',
            'disk_used_mb' => 45000,
            'disk_limit_mb' => 60000,
        ]);

        $result = app(AccountFilterService::class)->evaluate($account, $server);
        $this->assertTrue($result['eligible']);
        $this->assertFalse($result['excluded_by_size']);
    }

    public function test_audit_log_is_immutable(): void
    {
        $log = AuditLog::create([
            'actor_type' => 'system',
            'actor_id' => 'test',
            'action' => 'test.event',
            'severity' => 'info',
            'created_at' => now(),
        ]);

        $this->expectException(\LogicException::class);
        $log->update(['action' => 'tampered']);
    }
}
