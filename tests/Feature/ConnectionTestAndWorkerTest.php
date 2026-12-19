<?php

namespace Tests\Feature;

use App\Models\StorageRepository;
use App\Models\User;
use App\Services\Provisioning\ServerAutoProvisioner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use phpseclib4\Net\SSH2;
use Tests\TestCase;

/**
 * "Test Connection" runs immediately (no queue) and changes nothing remotely;
 * queue workers are started by the scheduler so one cron line is enough.
 */
class ConnectionTestAndWorkerTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'secret-password-123',
            'role' => 'super_admin', 'is_active' => true,
        ]);
    }

    private function destination(): StorageRepository
    {
        return StorageRepository::create([
            'name' => 'Backup WHM', 'driver' => 'local_ssh', 'bucket' => '/home/bkpstore/backups', 'region' => 'local',
            'base_path' => 'backupguard', 'ssh_host' => '10.0.0.9', 'ssh_port' => 22,
            'ssh_username' => 'bkpstore', 'encrypted_ssh_password' => 'account-pass',
            'encrypted_restic_password' => str_repeat('p', 48), 'retention_policy' => ['keep_within_days' => 7],
            'is_default' => true, 'is_active' => true, 'provisioning_status' => 'pending',
        ]);
    }

    public function test_connection_check_is_read_only_and_reports_folder_state(): void
    {
        $ssh = new class extends SSH2
        {
            /** @var list<string> */
            public array $commands = [];

            public function __construct() {}

            public function setTimeout(int $timeout): void {}

            public function exec(string $command, ?\Closure $callback = null): ?string
            {
                $this->commands[] = $command;

                return match (true) {
                    $command === 'id -u' => "1005\n",
                    str_contains($command, 'df -P') => "120\n",
                    str_contains($command, '[ -d ') => "missing\n",
                    default => '',
                };
            }
        };

        $lines = app(ServerAutoProvisioner::class)->testConnection('10.0.0.9', 22, 'bkpstore', 'pw', null, '/home/bkpstore/backups', $ssh);
        $text = implode("\n", $lines);

        $this->assertStringContainsString('SSH login bkpstore@10.0.0.9:22 OK', $text);
        $this->assertStringContainsString('normal account (uid 1005)', $text);
        $this->assertStringContainsString('does not exist yet', $text);
        $this->assertStringContainsString('120 GB', $text);
        foreach ($ssh->commands as $command) {
            $this->assertDoesNotMatchRegularExpression('/\b(mkdir|rm|chmod|chown|useradd|>>)\b/', $command, 'the test must not change anything');
        }
    }

    public function test_test_connection_button_shows_result_without_using_the_queue(): void
    {
        $repo = $this->destination();
        $this->mock(ServerAutoProvisioner::class)
            ->shouldReceive('testConnection')->once()
            ->andReturn(['SSH login bkpstore@10.0.0.9:22 OK (40 ms).']);

        $this->actingAs($this->admin())
            ->from('/admin/repositories')
            ->post("/admin/repositories/{$repo->id}/test-connection")
            ->assertRedirect('/admin/repositories')
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'passed') && str_contains($s, 'OK'));

        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_failed_login_is_shown_as_an_error(): void
    {
        $repo = $this->destination();
        $this->mock(ServerAutoProvisioner::class)
            ->shouldReceive('testConnection')->once()
            ->andThrow(new \RuntimeException('SSH login failed for bkpstore@10.0.0.9:22.'));

        $this->actingAs($this->admin())
            ->from('/admin/repositories')
            ->post("/admin/repositories/{$repo->id}/test-connection")
            ->assertSessionHasErrors('test');
    }

    public function test_scheduler_starts_queue_workers_for_every_queue(): void
    {
        $commands = collect(app(Schedule::class)->events())->pluck('command')->implode("\n");

        $this->assertStringContainsString('queue:work --queue=maintenance ', $commands);
        $this->assertStringContainsString('queue:work --queue=backups-high,backups-default ', $commands);
        $this->assertGreaterThan(43000, config('queue.connections.database.retry_after'), 'long backups must not be retried while still running');
    }

    public function test_banner_warns_when_jobs_are_stuck(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert([
            'queue' => 'maintenance', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subMinutes(10)->getTimestamp(), 'created_at' => now()->subMinutes(10)->getTimestamp(),
        ]);

        $this->actingAs($this->admin())->get('/admin/repositories')
            ->assertOk()
            ->assertSee('background worker is not running')
            ->assertSee('php artisan schedule:run', false);
    }

    public function test_banner_stays_hidden_while_a_worker_is_busy_with_a_long_backup(): void
    {
        config(['queue.default' => 'database']);
        $old = now()->subMinutes(30)->getTimestamp();
        DB::table('jobs')->insert([
            ['queue' => 'backups-default', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => $old, 'available_at' => $old, 'created_at' => $old],
            ['queue' => 'backups-default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $old, 'created_at' => $old],
        ]);

        $this->actingAs($this->admin())->get('/admin/repositories')
            ->assertOk()
            ->assertDontSee('background worker is not running');
    }
}
