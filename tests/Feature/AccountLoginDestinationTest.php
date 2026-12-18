<?php

namespace Tests\Feature;

use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Services\Provisioning\ServerAutoProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use phpseclib4\Net\SSH2;
use Tests\TestCase;

/**
 * A destination may be a cPanel account on the backup server instead of root.
 */
class AccountLoginDestinationTest extends TestCase
{
    use RefreshDatabase;

    private function fakeSsh(string $uid, string $home): SSH2
    {
        return new class($uid, $home) extends SSH2
        {
            /** @var list<string> */
            public array $commands = [];

            public function __construct(private string $uid, private string $home) {}

            public function setTimeout(int $timeout): void {}

            public function enableQuietMode(): void {}

            public function getExitStatus(): ?int
            {
                return 0;
            }

            public function getStdError(): string
            {
                return '';
            }

            public function exec(string $command, ?\Closure $callback = null): ?string
            {
                $this->commands[] = $command;

                return match (true) {
                    $command === 'id -u' => $this->uid."\n",
                    $command === 'printf %s "$HOME"' => $this->home,
                    str_contains($command, 'df -P') => "120\n",
                    default => '',
                };
            }
        };
    }

    private function destination(string $user, string $path): StorageRepository
    {
        return StorageRepository::create([
            'name' => 'Backup WHM', 'driver' => 'local_ssh', 'bucket' => $path, 'region' => 'local',
            'base_path' => 'backupguard', 'ssh_host' => '10.0.0.9', 'ssh_port' => 22,
            'ssh_username' => $user, 'encrypted_ssh_password' => 'account-pass',
            'encrypted_restic_password' => str_repeat('p', 48), 'retention_policy' => ['keep_within_days' => 7],
            'is_default' => true, 'is_active' => true, 'provisioning_status' => 'pending',
        ]);
    }

    public function test_cpanel_account_login_uses_that_account_and_changes_nothing_else(): void
    {
        $repo = $this->destination('bkpstore', '/home/bkpstore/backups');
        $ssh = $this->fakeSsh('1005', '/home/bkpstore');

        $result = app(ServerAutoProvisioner::class)->provisionBackupVault($repo, $ssh);

        $this->assertSame('ready', $result->provisioning_status);
        $this->assertSame('bkpstore', $result->ssh_username, 'backups are written as the cPanel account');
        $this->assertNull($result->encrypted_ssh_password, 'password is deleted after setup');
        $this->assertNotEmpty($result->encrypted_ssh_private_key);
        $this->assertStringContainsString('sftp:bkpstore@10.0.0.9:/home/bkpstore/backups/backupguard/', $result->accountRepositoryUri(
            new CpanelAccount(['username' => 'x', 'whm_server_id' => 'srv'])
        ));

        $all = implode("\n", $ssh->commands);
        $this->assertStringNotContainsString('useradd', $all, 'no system user is created');
        $this->assertStringNotContainsString('setfacl', $all);
        $this->assertStringContainsString('restrict ssh-rsa', $all, 'key is limited to SFTP');
        $this->assertStringContainsString('/home/bkpstore/backups/backupguard', $all);
    }

    public function test_cpanel_account_path_must_stay_inside_its_home_and_away_from_website(): void
    {
        $outside = $this->destination('bkpstore', '/backup/data');
        try {
            app(ServerAutoProvisioner::class)->provisionBackupVault($outside, $this->fakeSsh('1005', '/home/bkpstore'));
            $this->fail('Path outside the account home must be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('/home/bkpstore/backups', $e->getMessage());
        }
        $this->assertSame('failed', $outside->fresh()->provisioning_status);

        $web = $this->destination('bkpstore', '/home/bkpstore/public_html/bk');
        $this->expectException(\RuntimeException::class);
        app(ServerAutoProvisioner::class)->provisionBackupVault($web, $this->fakeSsh('1005', '/home/bkpstore'));
    }

    public function test_root_login_still_creates_backup_runner(): void
    {
        $repo = $this->destination('root', '/backup/backupguard');
        $ssh = $this->fakeSsh('0', '/root');

        $result = app(ServerAutoProvisioner::class)->provisionBackupVault($repo, $ssh);

        $this->assertSame('backup-runner', $result->ssh_username);
        $this->assertStringContainsString('useradd', implode("\n", $ssh->commands));
    }
}
