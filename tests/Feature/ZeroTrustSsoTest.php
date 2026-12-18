<?php

namespace Tests\Feature;

use App\Jobs\ExecuteRestoreJob;
use App\Jobs\RunAccountBackupJob;
use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Models\WhmServer;
use App\Services\Auth\SsoAuthenticationException;
use App\Services\Auth\ZeroTrustSsoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ZeroTrustSsoTest extends TestCase
{
    use RefreshDatabase;

    private function seedTwoAccounts(): array
    {
        $repo = StorageRepository::create([
            'name' => 'Vault',
            'driver' => 's3',
            'bucket' => 'vault-bkt',
            'region' => 'us-east-1',
            'base_path' => 'isolated',
            'encrypted_restic_password' => 'vault-secret-1234',
            'retention_policy' => ['keep_within_days' => 7],
            'is_default' => true,
            'is_active' => true,
        ]);

        $server = WhmServer::create([
            'name' => 'WHM 1',
            'hostname' => 'whm1.test.local',
            'ssh_port' => 22,
            'whm_port' => 2087,
            'whm_username' => 'root',
            'encrypted_whm_token' => 'tok',
            'encrypted_ssh_private_key' => 'key',
            'ssh_runner_user' => 'backup-runner',
            'allowed_ip_cidr' => '127.0.0.1/32',
            'status' => 'active',
            'backup_engine' => 'restic',
            'isolated_repo_prefix' => 'servers/whm1',
        ]);

        $acctA = CpanelAccount::create([
            'whm_server_id' => $server->id,
            'storage_repository_id' => $repo->id,
            'username' => 'usera',
            'domain' => 'usera.com',
            'disk_used_mb' => 1200,
        ]);

        $acctB = CpanelAccount::create([
            'whm_server_id' => $server->id,
            'storage_repository_id' => $repo->id,
            'username' => 'userb',
            'domain' => 'userb.com',
            'disk_used_mb' => 1500,
        ]);

        $snapB = BackupSnapshot::create([
            'cpanel_account_id' => $acctB->id,
            'storage_repository_id' => $repo->id,
            'engine' => 'restic',
            'restic_snapshot_id' => str_repeat('b', 64),
            'short_id' => 'bbbbbbbb',
            'size_bytes' => 500000,
            'status' => 'verified',
            'snapshot_time' => now(),
        ]);

        return [$server, $acctA, $acctB, $snapB];
    }

    public function test_sso_token_can_only_be_consumed_once_and_blocks_replay(): void
    {
        [, $acctA] = $this->seedTwoAccounts();

        /** @var ZeroTrustSsoService $sso */
        $sso = app(ZeroTrustSsoService::class);
        $minted = $sso->mintLaunchToken($acctA, '127.0.0.1');

        $consumed = $sso->consumeLaunchToken($minted['token'], '127.0.0.1');
        $this->assertSame($acctA->id, $consumed['account']->id);

        // Second attempt must be blocked by atomic SETNX / Cache::add replay protection
        $this->expectException(SsoAuthenticationException::class);
        $sso->consumeLaunchToken($minted['token'], '127.0.0.1');
    }

    public function test_sso_token_rejects_mismatched_client_ip(): void
    {
        [, $acctA] = $this->seedTwoAccounts();

        $sso = app(ZeroTrustSsoService::class);
        $minted = $sso->mintLaunchToken($acctA, '203.0.113.50');

        $this->expectException(SsoAuthenticationException::class);
        $sso->consumeLaunchToken($minted['token'], '198.51.100.99');
    }

    public function test_cross_account_snapshot_access_is_blocked_with_403_and_audited(): void
    {
        [, $acctA, , $snapB] = $this->seedTwoAccounts();

        $sso = app(ZeroTrustSsoService::class);
        $minted = $sso->mintLaunchToken($acctA, '127.0.0.1');

        $this->get('/sso/consume?token='.urlencode($minted['token']))
            ->assertRedirect(route('portal.index'));

        // Account A attempts to access Account B's snapshot
        $this->get("/portal/snapshots/{$snapB->id}/files")
            ->assertStatus(403);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'security.cross_account_access_attempt',
            'severity' => 'critical',
        ]);
    }

    public function test_whm_sso_api_requires_valid_hmac_signature(): void
    {
        [$server, $acctA] = $this->seedTwoAccounts();

        $payload = json_encode([
            'whm_server_id' => $server->id,
            'username' => $acctA->username,
            'client_ip' => '127.0.0.1',
            'timestamp' => time(),
            'account_created_at' => time() - 86400,
        ], JSON_THROW_ON_ERROR);

        // Invalid signature rejected
        $this->postJson('/api/v1/sso/token', json_decode($payload, true), [
            'X-Backup-Signature' => 'deadbeef',
        ])->assertStatus(401);

        // Valid signature returns launch_url
        $sig = app(ZeroTrustSsoService::class)->signHmacPayload($payload);
        $this->call('POST', '/api/v1/sso/token', [], [], [], [
            'HTTP_X_BACKUP_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertStatus(200)->assertJsonStructure(['launch_url', 'expires_at']);
    }

    public function test_portal_full_backup_and_full_homedir_restore_queue_safely_and_block_foreign_db(): void
    {
        [, $acctA] = $this->seedTwoAccounts();
        $snapA = BackupSnapshot::create([
            'cpanel_account_id' => $acctA->id,
            'storage_repository_id' => $acctA->storage_repository_id,
            'engine' => 'restic',
            'restic_snapshot_id' => str_repeat('a', 64),
            'short_id' => 'aaaaaaaa',
            'size_bytes' => 500000,
            'status' => 'verified',
            'snapshot_time' => now(),
        ]);

        Queue::fake();

        $sso = app(ZeroTrustSsoService::class);
        $minted = $sso->mintLaunchToken($acctA, '127.0.0.1');
        $this->get('/sso/consume?token='.urlencode($minted['token']))->assertRedirect(route('portal.index'));

        // Portal renders all 5 modules including Full Account Backup & Restore
        $this->get('/portal')
            ->assertStatus(200)
            ->assertSee('Full Account Backup &amp; Restore', false)
            ->assertSee('Create Full Backup Now');

        // Trigger on-demand Full Backup
        $this->post('/portal/backup-now')->assertRedirect(route('portal.index'));
        Queue::assertPushed(RunAccountBackupJob::class);

        // Trigger Full Account Restore (full_homedir)
        $this->post("/portal/snapshots/{$snapA->id}/restore", [
            'restore_type' => 'full_homedir',
            'restore_mode' => 'in_place',
            'target_paths' => ['/home/usera'],
        ])->assertRedirect(route('portal.index', ['snapshot' => $snapA->id]));

        Queue::assertPushed(ExecuteRestoreJob::class);

        // Foreign database name (userb_db) must be rejected
        $this->post("/portal/snapshots/{$snapA->id}/restore", [
            'restore_type' => 'single_database',
            'restore_mode' => 'in_place',
            'target_database' => 'userb_secretdb',
            'target_paths' => ['/home/usera/.backup_staging/db/userb_secretdb.sql.gz'],
        ])->assertSessionHasErrors('restore');
    }
}
