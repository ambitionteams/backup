<?php

namespace Tests\Feature;

use App\Jobs\SyncWhmAccountsJob;
use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\RestoreRequest;
use App\Models\StorageRepository;
use App\Models\WhmServer;
use App\Services\Domain\AccountFilterService;
use App\Services\Restore\PathTraversalException;
use App\Services\Restore\SafeRestoreService;
use App\Services\Security\SecurityLogger;
use App\Services\Whm\WhmApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * One client must never reach another client's backups: not through a reused
 * username, and not through a database dump planted in their own home folder.
 */
class CrossAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function server(): array
    {
        $repo = StorageRepository::create([
            'name' => 'Vault',
            'driver' => 'local_ssh',
            'ssh_host' => '10.0.0.9',
            'bucket' => '/backup',
            'region' => 'local',
            'base_path' => 'backupguard',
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
            'storage_repository_id' => null,
        ]);
        $server->update(['encrypted_sso_secret' => 'server-secret']);

        return [$server, $repo];
    }

    private function requestToken(WhmServer $server, array $identity)
    {
        $payload = json_encode([
            'whm_server_id' => $server->id,
            'username' => 'john',
            'client_ip' => '127.0.0.1',
            'timestamp' => time(),
        ] + $identity, JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/v1/sso/token', [], [], [], [
            'HTTP_X_BACKUP_SIGNATURE' => hash_hmac('sha256', $payload, 'server-secret'),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $payload);
    }

    public function test_reused_username_cannot_open_the_old_clients_portal(): void
    {
        Queue::fake();
        [$server, $repo] = $this->server();
        CpanelAccount::create([
            'whm_server_id' => $server->id, 'storage_repository_id' => $repo->id,
            'username' => 'john', 'domain' => 'old.com',
            'cpanel_uuid' => 'uuid-old-john', 'cpanel_created_at' => 1600000000,
        ]);

        // The original client gets in.
        $this->requestToken($server, ['account_uuid' => 'uuid-old-john', 'account_created_at' => 1600000000])
            ->assertOk()->assertJsonStructure(['launch_url']);

        // A new client who took the freed username is refused, and a sync is queued.
        $this->requestToken($server, ['account_uuid' => 'uuid-new-john', 'account_created_at' => 1800000000])
            ->assertStatus(409);
        Queue::assertPushed(SyncWhmAccountsJob::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sso.account_identity_mismatch']);

        // A request without any identity (old plugin, forged page) is refused.
        $this->requestToken($server, [])->assertStatus(422);
    }

    public function test_record_from_before_identities_rejects_an_account_created_later(): void
    {
        Queue::fake();
        [$server, $repo] = $this->server();
        $legacy = CpanelAccount::create([
            'whm_server_id' => $server->id, 'storage_repository_id' => $repo->id,
            'username' => 'john', 'domain' => 'old.com',
        ]);

        $this->requestToken($server, ['account_created_at' => $legacy->created_at->getTimestamp() + 86400])
            ->assertStatus(409);

        // The real, older account is accepted and its identity is remembered.
        $this->requestToken($server, ['account_uuid' => 'uuid-john', 'account_created_at' => 1500000000])->assertOk();
        $this->assertSame('uuid-john', $legacy->fresh()->cpanel_uuid);
    }

    public function test_sync_archives_old_record_when_username_is_reused(): void
    {
        [$server, $repo] = $this->server();
        $old = CpanelAccount::create([
            'whm_server_id' => $server->id, 'storage_repository_id' => $repo->id,
            'username' => 'john', 'domain' => 'old.com',
            'cpanel_uuid' => 'uuid-old-john', 'encrypted_repo_password' => 'old-john-key',
        ]);
        $old->forceFill(['repo_dir' => null])->save(); // folder named after the username, as before
        $oldRepoUri = $repo->accountRepositoryUri($old);
        $snapshot = BackupSnapshot::create([
            'cpanel_account_id' => $old->id, 'storage_repository_id' => $repo->id, 'engine' => 'restic',
            'restic_snapshot_id' => str_repeat('a', 64), 'short_id' => 'aaaaaaaa', 'size_bytes' => 1,
            'status' => 'verified', 'snapshot_time' => now(),
        ]);

        $whm = $this->createMock(WhmApiClient::class);
        $whm->method('listAccounts')->willReturn([[
            'username' => 'john', 'uuid' => 'uuid-new-john', 'created_at' => 1800000000,
            'domain' => 'new.com', 'email' => null, 'partition' => 'home', 'uid' => 1001, 'gid' => 1001,
            'disk_used_mb' => 100, 'disk_limit_mb' => 0, 'is_suspended' => false,
        ]]);
        $whm->method('listAddonDomains')->willReturn([]);
        $whm->method('listDatabases')->willReturn([]);

        (new SyncWhmAccountsJob($server->id))->handle($whm, app(AccountFilterService::class), app(SecurityLogger::class));

        $new = CpanelAccount::where('whm_server_id', $server->id)->where('username', 'john')->firstOrFail();
        $archived = CpanelAccount::withTrashed()->findOrFail($old->id);

        $this->assertNotSame($old->id, $new->id);
        $this->assertSame('uuid-new-john', $new->cpanel_uuid);
        $this->assertNotSame('old-john-key', $new->encrypted_repo_password);
        $this->assertNotSame($oldRepoUri, $repo->accountRepositoryUri($new), 'new client must get a new repository folder');
        $this->assertSame(0, BackupSnapshot::forAccount($new->id)->count());

        $this->assertTrue($archived->trashed());
        $this->assertStringStartsWith('john.replaced.', $archived->username);
        $this->assertSame($oldRepoUri, $repo->accountRepositoryUri($archived), 'old backups stay where they are');
        $this->assertSame($old->id, $snapshot->fresh()->cpanel_account_id);
    }

    public function test_same_account_keeps_its_record_on_sync(): void
    {
        [$server, $repo] = $this->server();
        $acct = CpanelAccount::create([
            'whm_server_id' => $server->id, 'storage_repository_id' => $repo->id,
            'username' => 'john', 'domain' => 'john.com', 'cpanel_uuid' => 'uuid-john',
        ]);

        $whm = $this->createMock(WhmApiClient::class);
        $whm->method('listAccounts')->willReturn([[
            'username' => 'john', 'uuid' => 'uuid-john', 'created_at' => 1600000000,
            'domain' => 'john.com', 'email' => null, 'partition' => 'home', 'uid' => 1001, 'gid' => 1001,
            'disk_used_mb' => 100, 'disk_limit_mb' => 0, 'is_suspended' => false,
        ]]);
        $whm->method('listAddonDomains')->willReturn([]);
        $whm->method('listDatabases')->willReturn([]);

        (new SyncWhmAccountsJob($server->id))->handle($whm, app(AccountFilterService::class), app(SecurityLogger::class));

        $this->assertSame(1, CpanelAccount::withTrashed()->count());
        $this->assertSame(1600000000, $acct->fresh()->cpanel_created_at);
    }

    public function test_database_restore_is_limited_to_databases_cpanel_lists_for_the_account(): void
    {
        [$server, $repo] = $this->server();
        $acct = CpanelAccount::create([
            'whm_server_id' => $server->id, 'storage_repository_id' => $repo->id,
            'username' => 'usera', 'domain' => 'a.com',
            'databases_meta' => [['database' => 'usera_wp'], ['database' => 'userb_shop']],
        ]);
        $snapshot = BackupSnapshot::create([
            'cpanel_account_id' => $acct->id, 'storage_repository_id' => $repo->id, 'engine' => 'restic',
            'restic_snapshot_id' => str_repeat('a', 64), 'short_id' => 'aaaaaaaa', 'size_bytes' => 1,
            'status' => 'verified', 'snapshot_time' => now(),
        ]);

        $service = app(SafeRestoreService::class);
        $this->assertSame(['usera_wp'], $service->ownedDatabases($acct), 'foreign prefix is ignored even if listed');

        $build = new \ReflectionMethod($service, 'buildRemoteSafeRestoreCommand');
        $request = fn (array $attrs) => new RestoreRequest($attrs + [
            'cpanel_account_id' => $acct->id, 'backup_snapshot_id' => $snapshot->id, 'restore_mode' => 'in_place',
        ]);

        // A database the account does not own (prefix match alone is not enough).
        try {
            $build->invoke($service, $acct, $snapshot, $request(['restore_type' => 'single_database', 'target_database' => 'usera_notmine']), ['/home/usera'], '/root/stage');
            $this->fail('Database outside the cPanel list must be refused.');
        } catch (PathTraversalException) {
        }

        // Owned database: imported through a throw-away user, never as MySQL root.
        $single = $build->invoke($service, $acct, $snapshot, $request(['restore_type' => 'single_database', 'target_database' => 'usera_wp']), ['/home/usera'], '/root/stage');
        $this->assertStringContainsString('bg_import '.escapeshellarg('usera_wp'), $single);
        $this->assertStringContainsString('GRANT ALL PRIVILEGES ON', $single);
        $this->assertStringContainsString('DROP USER', $single);
        $this->assertStringNotContainsString('| mysql '.escapeshellarg('usera_wp'), $single);

        // Full restore imports only listed databases, not whatever *.sql.gz the client planted.
        $full = $build->invoke($service, $acct, $snapshot, $request(['restore_type' => 'full_homedir']), ['/home/usera'], '/root/stage');
        $this->assertStringContainsString('bg_import '.escapeshellarg('usera_wp'), $full);
        $this->assertStringNotContainsString('userb_shop', $full);
        $this->assertStringNotContainsString('*.sql.gz', $full);
    }
}
