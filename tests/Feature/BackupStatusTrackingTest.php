<?php

namespace Tests\Feature;

use App\Jobs\DispatchServerBackupsJob;
use App\Jobs\RunAccountBackupJob;
use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Models\User;
use App\Models\WhmServer;
use App\Services\Domain\AccountFilterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The admin can see, per account, whether a backup is queued/running/OK/failed and why.
 */
class BackupStatusTrackingTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: WhmServer, 1: CpanelAccount} */
    private function fixture(string $status = 'active'): array
    {
        $repo = StorageRepository::create([
            'name' => 'Vault', 'driver' => 'local_ssh', 'bucket' => '/backup', 'region' => 'local',
            'base_path' => 'backupguard', 'ssh_host' => '10.0.0.9', 'ssh_port' => 22, 'ssh_username' => 'backup-runner',
            'encrypted_restic_password' => str_repeat('p', 48), 'retention_policy' => ['keep_within_days' => 7],
            'is_default' => true, 'is_active' => true, 'provisioning_status' => 'ready',
        ]);
        $server = WhmServer::create([
            'name' => 'WHM 1', 'hostname' => 'whm1.test.local', 'ssh_port' => 22, 'whm_port' => 2087,
            'whm_username' => 'root', 'encrypted_whm_token' => 'tok', 'encrypted_ssh_private_key' => 'key',
            'ssh_runner_user' => 'backup-runner', 'allowed_ip_cidr' => '127.0.0.1/32', 'status' => $status,
            'provisioning_status' => 'ready', 'backup_engine' => 'restic', 'isolated_repo_prefix' => 'servers/whm1',
            'backups_enabled' => true, 'storage_repository_id' => $repo->id,
            'size_filter_mode' => AccountFilterService::MODE_MIN, 'account_size_limit_mb' => 20480, 'enforce_size_limit' => true,
        ]);
        $account = CpanelAccount::create([
            'whm_server_id' => $server->id, 'storage_repository_id' => $repo->id,
            'username' => 'bigsite', 'domain' => 'bigsite.com', 'disk_used_mb' => 30000,
        ]);

        return [$server, $account];
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'secret-password-123',
            'role' => 'super_admin', 'is_active' => true,
        ]);
    }

    public function test_unreachable_health_probe_does_not_silently_skip_the_nightly_run(): void
    {
        Queue::fake();
        [$server, $account] = $this->fixture('unreachable');

        app()->call([new DispatchServerBackupsJob($server->id), 'handle']);

        Queue::assertPushed(RunAccountBackupJob::class, fn ($job) => $job->cpanelAccountId === $account->id);
        $this->assertSame('queued', $account->fresh()->last_backup_status);
    }

    public function test_maintenance_status_pauses_backups(): void
    {
        Queue::fake();
        [$server] = $this->fixture('maintenance');

        app()->call([new DispatchServerBackupsJob($server->id), 'handle']);

        Queue::assertNotPushed(RunAccountBackupJob::class);
    }

    public function test_final_failure_reason_is_saved_and_shown(): void
    {
        [$server, $account] = $this->fixture();

        (new RunAccountBackupJob($account->id))->failed(new \RuntimeException('restic: repository is locked by another process'));

        $account->refresh();
        $this->assertSame('failed', $account->last_backup_status);
        $this->assertStringContainsString('repository is locked', $account->last_backup_error);

        $admin = $this->admin();
        $this->actingAs($admin)->get('/admin/accounts?filter=failed')
            ->assertOk()->assertSee('bigsite')->assertSee('FAILED')->assertSee('repository is locked');

        $this->actingAs($admin)->get('/admin/servers')
            ->assertOk()->assertSee('1 failed');
    }

    public function test_health_check_error_is_shown_on_the_server_card(): void
    {
        [$server] = $this->fixture('unreachable');
        $server->update(['last_health_error' => 'ssh: connect to host whm1.test.local port 22: Connection refused', 'last_health_check_at' => now()]);

        $this->actingAs($this->admin())->get('/admin/servers')
            ->assertOk()->assertSee('Health check failed')->assertSee('Connection refused');
    }

    public function test_slow_ssh_health_probe_marks_server_busy_not_unreachable(): void
    {
        [$server] = $this->fixture('unreachable');

        $whm = $this->mock(\App\Services\Whm\WhmApiClient::class);
        $whm->shouldReceive('verifyVersion')->andReturn([]);
        $ssh = $this->mock(\App\Services\Backup\SshRunner::class);
        $ssh->shouldReceive('getLoadAverage')->andThrow(new \App\Services\Backup\SshTimeoutException('whm1.test.local did not answer within 60 seconds over SSH (the server is probably busy).'));

        (new \App\Jobs\ServerHealthCheckJob($server->id))->handle($whm, $ssh);

        $server->refresh();
        $this->assertSame('active', $server->status);
        $this->assertStringContainsString('did not answer within 60 seconds', $server->last_health_error);

        $this->actingAs($this->admin())->get('/admin/servers')
            ->assertOk()->assertSee('Health check slow')->assertSee('Backups are not affected')->assertDontSee('Health check failed');
    }

    public function test_backup_whose_worker_died_is_requeued_and_frees_the_server_slot(): void
    {
        config(['queue.default' => 'database']);
        [$server, $dead] = $this->fixture();
        $alive = CpanelAccount::create([
            'whm_server_id' => $server->id, 'storage_repository_id' => $dead->storage_repository_id,
            'username' => 'livesite', 'domain' => 'livesite.com', 'disk_used_mb' => 30000,
        ]);
        $server->update(['max_concurrent_backups' => 2]);

        // Dead worker: slot + overlap lock taken, job reserved, no heartbeat for hours.
        $this->assertNotNull(RunAccountBackupJob::acquireServerSlot($server->id, 2, $dead->id));
        \Illuminate\Support\Facades\Cache::forget(RunAccountBackupJob::heartbeatKey($dead->id));
        \Illuminate\Support\Facades\Cache::lock(RunAccountBackupJob::overlapLockKey($dead->id), 44000)->get();
        $dead->update(['last_backup_status' => 'running', 'last_backup_attempt_at' => now()->subHours(8)]);
        \Illuminate\Support\Facades\DB::table('jobs')->insert([
            'queue' => 'backups-default', 'payload' => json_encode(['data' => ['command' => 'cpanelAccountId";s:36:"'.$dead->id.'"']]),
            'attempts' => 4, 'reserved_at' => now()->subHours(8)->timestamp, 'available_at' => now()->subHours(8)->timestamp, 'created_at' => now()->subHours(8)->timestamp,
        ]);

        // Live worker: long backup still sending heartbeats.
        $this->assertNotNull(RunAccountBackupJob::acquireServerSlot($server->id, 2, $alive->id));
        RunAccountBackupJob::beat($alive->id);
        $alive->update(['last_backup_status' => 'running', 'last_backup_attempt_at' => now()->subHours(2)]);

        $this->artisan('backup:recover-stale')->assertSuccessful();

        $this->assertSame('queued', $dead->fresh()->last_backup_status);
        $this->assertNull(\Illuminate\Support\Facades\DB::table('jobs')->value('reserved_at'), 'dead job goes back to the queue');
        $this->assertTrue(\Illuminate\Support\Facades\Cache::lock(RunAccountBackupJob::overlapLockKey($dead->id), 10)->get());
        $this->assertSame('running', $alive->fresh()->last_backup_status, 'live backup is left alone');
        $this->assertNotNull(RunAccountBackupJob::acquireServerSlot($server->id, 2, 'next'), 'dead slot is free again');
        $this->assertNull(RunAccountBackupJob::acquireServerSlot($server->id, 2, 'other'), 'live slot stays taken');
    }

    public function test_prune_and_check_share_the_server_slot_and_heartbeat(): void
    {
        [$server] = $this->fixture();
        $server->update(['max_concurrent_backups' => 1]);

        $ran = RunAccountBackupJob::withServerSlot($server, 'verify:acc-1', function () use ($server) {
            // Heartbeat is process-wide: the SshRunner inside ResticProcessRunner sees it too.
            $this->assertNotNull(\App\Services\Backup\SshRunner::$heartbeat);
            $this->assertTrue(\Illuminate\Support\Facades\Cache::has(RunAccountBackupJob::heartbeatKey('verify:acc-1')));
            $this->assertNull(RunAccountBackupJob::acquireServerSlot($server->id, 1, 'backup'), 'a backup waits while a check runs');
        });

        $this->assertTrue($ran);
        $this->assertNull(\App\Services\Backup\SshRunner::$heartbeat);
        $this->assertNotNull(RunAccountBackupJob::acquireServerSlot($server->id, 1, 'backup'), 'slot is free after the check');
        $this->assertSame('backups-default', (new \App\Jobs\VerifySnapshotIntegrityJob('s'))->queue);
        $this->assertSame('backups-default', (new \App\Jobs\PruneRetentionJob('a'))->queue);
    }

    public function test_backup_job_is_unique_per_account_and_tolerates_load_waits(): void
    {
        $job = new RunAccountBackupJob('acc-1');

        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeUnique::class, $job);
        $this->assertSame('acc-1', $job->uniqueId());
        $this->assertSame(0, $job->tries, 'waiting for a lower load must not use up attempts');
        $this->assertSame(3, $job->maxExceptions);
    }

    public function test_only_max_concurrent_backups_run_per_server_even_with_many_workers(): void
    {
        $first = RunAccountBackupJob::acquireServerSlot('srv-1', 1);
        $this->assertNotNull($first);
        $this->assertNull(RunAccountBackupJob::acquireServerSlot('srv-1', 1), 'a second worker must wait for the slot');
        $this->assertNotNull(RunAccountBackupJob::acquireServerSlot('srv-2', 1), 'other servers are independent');

        $first->release();
        $this->assertNotNull(RunAccountBackupJob::acquireServerSlot('srv-1', 1), 'slot is free again after the backup ends');
    }
}
