<?php

namespace Tests\Feature;

use App\Jobs\ProvisionBackupVaultJob;
use App\Jobs\ProvisionWhmServerJob;
use App\Jobs\RunAccountBackupJob;
use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Models\User;
use App\Models\WhmServer;
use App\Services\Backup\ResticProcessRunner;
use App\Services\Backup\SshRunner;
use App\Services\Domain\AccountFilterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Deleting a WHM server or destination stops all its work, but keeps the backup
 * records and encryption passwords so the files can still be opened later.
 */
class DeleteServerAndDestinationTest extends TestCase
{
    use RefreshDatabase;

    private WhmServer $server;

    private StorageRepository $repo;

    private CpanelAccount $account;

    private BackupSnapshot $snapshot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = $this->repository('Vault', '10.0.0.9', true);
        $this->server = WhmServer::create([
            'name' => 'WHM 1', 'hostname' => 'whm1.test.local', 'ssh_port' => 22, 'whm_port' => 2087,
            'whm_username' => 'root', 'encrypted_whm_token' => 'tok', 'encrypted_ssh_private_key' => 'key',
            'ssh_runner_user' => 'backup-runner', 'allowed_ip_cidr' => '127.0.0.1/32', 'status' => 'active',
            'provisioning_status' => 'ready', 'backup_engine' => 'restic', 'isolated_repo_prefix' => 'servers/custom-folder',
            'backups_enabled' => true, 'storage_repository_id' => $this->repo->id, 'max_concurrent_backups' => 1,
            'size_filter_mode' => AccountFilterService::MODE_ALL, 'account_size_limit_mb' => 20480, 'enforce_size_limit' => false,
        ]);
        $this->account = CpanelAccount::create([
            'whm_server_id' => $this->server->id, 'storage_repository_id' => $this->repo->id,
            'username' => 'bigsite', 'domain' => 'bigsite.com', 'disk_used_mb' => 30000,
            'encrypted_repo_password' => 'account-key', 'last_backup_status' => 'queued',
        ]);
        $this->snapshot = BackupSnapshot::create([
            'cpanel_account_id' => $this->account->id, 'storage_repository_id' => $this->repo->id,
            'restic_snapshot_id' => str_repeat('a', 64), 'short_id' => 'aaaaaaaa', 'status' => 'verified', 'snapshot_time' => now(),
        ]);
    }

    private function repository(string $name, string $host, bool $default): StorageRepository
    {
        return StorageRepository::create([
            'name' => $name, 'driver' => 'local_ssh', 'bucket' => '/backup', 'region' => 'local',
            'base_path' => 'backupguard', 'ssh_host' => $host, 'ssh_port' => 22, 'ssh_username' => 'backup-runner',
            'encrypted_ssh_private_key' => 'vault-key', 'encrypted_restic_password' => 'restic-pass',
            'retention_policy' => ['keep_within_days' => 7],
            'is_default' => $default, 'is_active' => true, 'provisioning_status' => 'ready',
        ]);
    }

    private function asAdmin(): static
    {
        return $this->actingAs(User::create([
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'secret-password-123',
            'role' => 'super_admin', 'is_active' => true,
        ]));
    }

    public function test_both_pages_show_a_delete_button(): void
    {
        $this->asAdmin();
        $this->get('/admin/servers')->assertOk()->assertSee(route('admin.servers.destroy', $this->server))->assertSee('Delete');
        $this->get('/admin/repositories')->assertOk()->assertSee(route('admin.repositories.destroy', $this->repo))->assertSee('Delete');
    }

    public function test_guests_cannot_delete(): void
    {
        $this->delete("/admin/servers/{$this->server->id}")->assertRedirect('/login');
        $this->delete("/admin/repositories/{$this->repo->id}")->assertRedirect('/login');
        $this->assertNotNull($this->server->fresh());
        $this->assertNotNull($this->repo->fresh());
    }

    public function test_deleting_a_server_stops_everything_and_keeps_backup_keys(): void
    {
        Queue::fake();
        $this->asAdmin()->delete("/admin/servers/{$this->server->id}")->assertRedirect('/admin/servers')->assertSessionHas('status');

        $this->assertSoftDeleted($this->server);
        $this->assertSoftDeleted($this->account);
        $server = WhmServer::withTrashed()->find($this->server->id);
        $this->assertNull($server->encrypted_ssh_private_key);
        $this->assertNull($server->encrypted_whm_token);
        $this->assertSame('account-key', CpanelAccount::withTrashed()->find($this->account->id)->encrypted_repo_password);
        $this->assertNotNull($this->snapshot->fresh());
        $this->assertDatabaseHas('audit_logs', ['action' => 'server.deleted']);

        $this->artisan('backup:health-check');
        $this->artisan('backup:sync-accounts');
        $this->artisan('backup:dispatch-scheduled');
        Queue::assertNothingPushed();

        // A backup that was already queued does nothing.
        $this->mock(ResticProcessRunner::class)->shouldNotReceive('backup');
        $this->mock(SshRunner::class)->shouldNotReceive('run', 'getLoadAverage');
        app()->call([new RunAccountBackupJob($this->account->id), 'handle']);

        foreach (['/admin', '/admin/servers', '/admin/accounts', '/admin/accounts?filter=orphaned', '/admin/snapshots', '/admin/repositories'] as $page) {
            $this->get($page)->assertOk();
        }
    }

    public function test_adding_a_deleted_server_again_brings_back_the_same_record_and_folder(): void
    {
        Queue::fake();
        $this->asAdmin()->delete("/admin/servers/{$this->server->id}");
        $this->post('/admin/servers', ['whm_url' => 'https://whm1.test.local:2087', 'root_username' => 'root', 'root_password' => 'new-pass'])
            ->assertSessionHasNoErrors();

        $server = WhmServer::sole();
        $this->assertSame($this->server->id, $server->id);
        $this->assertSame('servers/custom-folder', $server->isolated_repo_prefix);
        $this->assertSame('new-pass', $server->encrypted_root_password);
        $this->assertFalse($server->backups_enabled);
        Queue::assertPushed(ProvisionWhmServerJob::class);
    }

    public function test_deleting_a_destination_stops_its_jobs_and_never_uses_another_destination(): void
    {
        $this->repository('Other vault', '10.0.0.10', false);
        $this->asAdmin()->delete("/admin/repositories/{$this->repo->id}")
            ->assertRedirect('/admin/repositories')
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'whm1.test.local'));

        $this->assertSoftDeleted($this->repo);
        $this->assertFalse($this->server->fresh()->backups_enabled);
        $this->assertNull($this->server->fresh()->storage_repository_id);
        $repo = StorageRepository::withTrashed()->find($this->repo->id);
        $this->assertNull($repo->encrypted_ssh_private_key);
        $this->assertSame('restic-pass', $repo->encrypted_restic_password);
        $this->assertNotNull($this->snapshot->fresh());
        $this->assertDatabaseHas('audit_logs', ['action' => 'repository.deleted']);

        $this->mock(ResticProcessRunner::class)->shouldNotReceive('backup');
        $this->mock(SshRunner::class)->shouldNotReceive('run', 'getLoadAverage');
        app()->call([new RunAccountBackupJob($this->account->id), 'handle']);
        $this->assertSame('skipped', $this->account->fresh()->last_backup_status);
        $this->assertSame(RunAccountBackupJob::DESTINATION_DELETED, $this->account->fresh()->last_backup_error);

        foreach (['/admin', '/admin/servers', '/admin/accounts', '/admin/snapshots', '/admin/repositories'] as $page) {
            $this->get($page)->assertOk();
        }
    }

    public function test_adding_the_same_destination_again_keeps_its_encryption_password(): void
    {
        Queue::fake();
        $this->asAdmin()->delete("/admin/repositories/{$this->repo->id}");
        $this->post('/admin/repositories', ['ssh_host' => '10.0.0.9', 'root_username' => 'root', 'root_password' => 'pw', 'path' => '/backup'])
            ->assertSessionHasNoErrors();

        $repo = StorageRepository::sole();
        $this->assertSame($this->repo->id, $repo->id);
        $this->assertSame('restic-pass', $repo->encrypted_restic_password);
        $this->assertTrue($repo->is_active);
        Queue::assertPushed(ProvisionBackupVaultJob::class);
    }

    public function test_a_backup_already_running_is_cut_off_when_its_server_is_deleted(): void
    {
        $this->mock(SshRunner::class)->shouldReceive('getLoadAverage')->andReturn(0.1);
        $this->mock(ResticProcessRunner::class)->shouldReceive('backup')->once()->andReturnUsing(function () {
            (SshRunner::$heartbeat)(); // still there: carries on
            $this->asAdmin()->delete("/admin/servers/{$this->server->id}");
            (SshRunner::$heartbeat)();
            $this->fail('the heartbeat must stop the backup');
        });

        $this->expectExceptionMessage('Backup stopped: the server or destination was deleted.');
        app()->call([new RunAccountBackupJob($this->account->id), 'handle']);
    }
}
