<?php

namespace Tests\Feature;

use App\Jobs\DispatchServerBackupsJob;
use App\Jobs\ProvisionBackupVaultJob;
use App\Jobs\ProvisionWhmServerJob;
use App\Jobs\SyncWhmAccountsJob;
use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Models\User;
use App\Models\WhmServer;
use App\Services\Backup\SshRunner;
use App\Services\Domain\AccountFilterService;
use App\Services\Provisioning\ServerAutoProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class AutoProvisioningOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin',
            'email' => 'admin@backupserver.local',
            'password' => Hash::make('BackupGuard#2026!'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);
    }

    private function readyServerAndDestination(): array
    {
        $repo = StorageRepository::create([
            'name' => 'Vault',
            'driver' => 'local_ssh',
            'bucket' => '/backup/backupguard',
            'region' => 'local',
            'base_path' => 'backupguard',
            'ssh_host' => '10.0.0.9',
            'ssh_port' => 22,
            'ssh_username' => 'backup-runner',
            'encrypted_restic_password' => str_repeat('p', 48),
            'retention_policy' => ['keep_within_days' => 7],
            'is_default' => true,
            'is_active' => true,
            'provisioning_status' => 'ready',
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
            'provisioning_status' => 'ready',
            'backup_engine' => 'restic',
            'isolated_repo_prefix' => 'servers/whm1',
            'backups_enabled' => false,
        ]);

        return [$server, $repo];
    }

    public function test_whm_server_needs_only_url_and_root_login(): void
    {
        Queue::fake();

        $this->actingAs($this->admin())->post('/admin/servers', [
            'whm_url' => 'https://WHM03.example.com:2087/',
            'root_username' => 'root',
            'root_password' => 'S3cret-root-pass',
        ])->assertRedirect(route('admin.servers.index'))->assertSessionHasNoErrors();

        $server = WhmServer::firstOrFail();
        $this->assertSame('whm03.example.com', $server->hostname);
        $this->assertSame(2087, $server->whm_port);
        $this->assertSame(22, $server->ssh_port);
        $this->assertSame('servers/whm03-example-com', $server->isolated_repo_prefix);
        $this->assertSame('restic', $server->backup_engine);
        $this->assertSame('pending', $server->provisioning_status);
        $this->assertSame('S3cret-root-pass', $server->encrypted_root_password);
        $this->assertNull($server->encrypted_whm_token);
        // Business rule: only accounts above 20 GB, and nothing runs until a destination is chosen
        $this->assertSame(AccountFilterService::MODE_MIN, $server->size_filter_mode);
        $this->assertSame(20480, $server->account_size_limit_mb);
        $this->assertFalse($server->backups_enabled);

        Queue::assertPushed(ProvisionWhmServerJob::class, fn ($job) => $job->whmServerId === $server->id);
    }

    public function test_duplicate_whm_server_is_rejected(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $payload = ['whm_url' => '203.0.113.5', 'root_username' => 'root', 'root_password' => 'x'];
        $this->actingAs($admin)->post('/admin/servers', $payload);
        $this->actingAs($admin)->post('/admin/servers', $payload)->assertSessionHasErrors('whm_url');

        $this->assertSame(1, WhmServer::count());
    }

    public function test_destination_needs_ip_root_login_and_path(): void
    {
        Queue::fake();

        $this->actingAs($this->admin())->post('/admin/repositories', [
            'ssh_host' => '10.20.30.50',
            'root_username' => 'root',
            'root_password' => 'vault-root-pass',
            'path' => '/backup/backupguard/',
        ])->assertRedirect(route('admin.repositories.index'))->assertSessionHasNoErrors();

        $repo = StorageRepository::firstOrFail();
        $this->assertSame('local_ssh', $repo->driver);
        $this->assertSame('10.20.30.50', $repo->ssh_host);
        $this->assertSame('/backup/backupguard', $repo->bucket);
        $this->assertSame('10.20.30.50:/backup/backupguard', $repo->name);
        $this->assertTrue($repo->is_default);
        $this->assertSame(48, strlen($repo->encrypted_restic_password));
        $this->assertSame(7, $repo->keepWithinDays());

        Queue::assertPushed(ProvisionBackupVaultJob::class, fn ($job) => $job->storageRepositoryId === $repo->id);
    }

    public function test_destination_rejects_system_paths(): void
    {
        Queue::fake();
        $admin = $this->admin();

        foreach (['/etc/backups', '/', '/usr/local/x', '../../root', '/home'] as $path) {
            $this->actingAs($admin)->post('/admin/repositories', [
                'ssh_host' => '10.20.30.50',
                'root_username' => 'root',
                'root_password' => 'x',
                'path' => $path,
            ])->assertSessionHasErrors('path');
        }

        $this->assertSame(0, StorageRepository::count());
    }

    public function test_safe_vault_path_normalizes(): void
    {
        $this->assertSame('/backup/bg', ServerAutoProvisioner::assertSafeVaultPath(' /backup/bg/ '));
        $this->assertSame('/mnt/disk2/backups', ServerAutoProvisioner::assertSafeVaultPath('mnt/disk2/backups'));

        $this->expectException(RuntimeException::class);
        ServerAutoProvisioner::assertSafeVaultPath('/backup/../etc');
    }

    public function test_start_backups_assigns_destination_and_queues_first_run(): void
    {
        Bus::fake();
        [$server, $repo] = $this->readyServerAndDestination();
        $account = CpanelAccount::create([
            'whm_server_id' => $server->id,
            'username' => 'bigsite',
            'domain' => 'bigsite.com',
            'disk_used_mb' => 30000,
        ]);

        $this->actingAs($this->admin())->post("/admin/servers/{$server->id}/backup-job", [
            'storage_repository_id' => $repo->id,
            'size_filter_mode' => 'min',
            'account_size_limit_gb' => 20,
            'action' => 'start',
        ])->assertSessionHasNoErrors();

        $server->refresh();
        $this->assertTrue($server->backups_enabled);
        $this->assertSame($repo->id, $server->storage_repository_id);
        $this->assertSame(20480, $server->account_size_limit_mb);
        $this->assertSame($repo->id, $account->fresh()->storage_repository_id);

        Bus::assertChained([SyncWhmAccountsJob::class, DispatchServerBackupsJob::class]);
    }

    public function test_cannot_start_backups_before_destination_is_ready(): void
    {
        Bus::fake();
        [$server, $repo] = $this->readyServerAndDestination();
        $repo->update(['provisioning_status' => 'provisioning']);

        $this->actingAs($this->admin())->post("/admin/servers/{$server->id}/backup-job", [
            'storage_repository_id' => $repo->id,
            'size_filter_mode' => 'min',
            'account_size_limit_gb' => 20,
            'action' => 'start',
        ])->assertSessionHasErrors('storage_repository_id');

        $this->assertFalse($server->fresh()->backups_enabled);
        Bus::assertNothingDispatched();
    }

    public function test_size_rule_modes(): void
    {
        [$server] = $this->readyServerAndDestination();
        $filter = app(AccountFilterService::class);
        $small = CpanelAccount::create(['whm_server_id' => $server->id, 'username' => 'small', 'domain' => 's.com', 'disk_used_mb' => 5000]);
        $exact = CpanelAccount::create(['whm_server_id' => $server->id, 'username' => 'exact', 'domain' => 'e.com', 'disk_used_mb' => 20480]);
        $big = CpanelAccount::create(['whm_server_id' => $server->id, 'username' => 'big', 'domain' => 'b.com', 'disk_used_mb' => 25000]);

        $server->update(['size_filter_mode' => 'min', 'account_size_limit_mb' => 20480, 'enforce_size_limit' => true]);
        $this->assertFalse($filter->evaluate($small, $server)['eligible']);
        $this->assertFalse($filter->evaluate($exact, $server)['eligible']); // "above 20 GB" is strict
        $this->assertTrue($filter->evaluate($big, $server)['eligible']);
        $this->assertSame(AccountFilterService::BELOW_MIN_REASON, $filter->evaluate($small, $server)['reason']);

        $server->update(['size_filter_mode' => 'max']);
        $this->assertTrue($filter->evaluate($small, $server)['eligible']);
        $this->assertTrue($filter->evaluate($exact, $server)['eligible']);
        $this->assertFalse($filter->evaluate($big, $server)['eligible']);

        $server->update(['size_filter_mode' => 'all', 'enforce_size_limit' => false]);
        $this->assertTrue($filter->evaluate($small, $server)['eligible']);
        $this->assertTrue($filter->evaluate($big, $server)['eligible']);
    }

    public function test_scheduled_dispatch_skips_servers_without_backups_enabled(): void
    {
        Bus::fake();
        [$server] = $this->readyServerAndDestination();

        $this->artisan('backup:dispatch-scheduled')->assertSuccessful();
        Bus::assertNothingDispatched();

        $server->update(['backups_enabled' => true]);
        $this->artisan('backup:dispatch-scheduled')->assertSuccessful();
        Bus::assertChained([SyncWhmAccountsJob::class, DispatchServerBackupsJob::class]);
    }

    public function test_ssh_stdin_carries_secrets_not_the_command_line(): void
    {
        $stdin = app(SshRunner::class)->buildStdin(
            ['RESTIC_PASSWORD' => "p@ss word\nx", 'RESTIC_REPOSITORY' => 'sftp:u@h:/r'],
            'restic snapshots --json'
        );

        $this->assertSame(
            'RESTIC_PASSWORD '.base64_encode("p@ss word\nx")."\nRESTIC_REPOSITORY ".base64_encode('sftp:u@h:/r')."\n\nrestic snapshots --json\n",
            $stdin
        );
        $this->assertStringNotContainsString('p@ss word', $stdin);

        $this->expectException(\InvalidArgumentException::class);
        app(SshRunner::class)->buildStdin(['bad name' => 'x'], 'true');
    }

    public function test_sso_token_accepts_per_server_secret(): void
    {
        [$server] = $this->readyServerAndDestination();
        $server->update(['encrypted_sso_secret' => 'per-server-secret']);
        CpanelAccount::create(['whm_server_id' => $server->id, 'username' => 'usera', 'domain' => 'a.com', 'disk_used_mb' => 1, 'cpanel_uuid' => 'uuid-usera']);

        $payload = json_encode([
            'whm_server_id' => $server->id,
            'username' => 'usera',
            'client_ip' => '127.0.0.1',
            'timestamp' => time(),
            'account_uuid' => 'uuid-usera',
        ], JSON_THROW_ON_ERROR);

        $post = fn (string $secret) => $this->call('POST', '/api/v1/sso/token', [], [], [], [
            'HTTP_X_BACKUP_SIGNATURE' => hash_hmac('sha256', $payload, $secret),
            'CONTENT_TYPE' => 'application/json',
        ], $payload);

        $post('per-server-secret')->assertStatus(200)->assertJsonStructure(['launch_url']);
        $post((string) config('backupserver.sso.hmac_secret'))->assertStatus(401);
    }

    public function test_load_threshold_follows_cpu_cores(): void
    {
        $this->assertSame(1.0, ServerAutoProvisioner::loadThresholdForCores(1));
        $this->assertSame(3.2, ServerAutoProvisioner::loadThresholdForCores(4));
        $this->assertSame(12.8, ServerAutoProvisioner::loadThresholdForCores(16));
    }
}
