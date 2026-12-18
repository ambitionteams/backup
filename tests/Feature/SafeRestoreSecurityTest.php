<?php

namespace Tests\Feature;

use App\Models\CpanelAccount;
use App\Models\WhmServer;
use App\Services\Restore\PathTraversalException;
use App\Services\Restore\SafeRestoreService;
use App\Services\Restore\SymlinkEscapeException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SafeRestoreSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function makeAccount(): CpanelAccount
    {
        $server = WhmServer::create([
            'name' => 'WHM Sec',
            'hostname' => 'whm-sec.local',
            'ssh_port' => 22,
            'whm_port' => 2087,
            'whm_username' => 'root',
            'encrypted_whm_token' => 'tok',
            'encrypted_ssh_private_key' => 'key',
            'ssh_runner_user' => 'backup-runner',
            'allowed_ip_cidr' => '127.0.0.1/32',
            'status' => 'active',
            'backup_engine' => 'restic',
            'isolated_repo_prefix' => 'servers/sec',
        ]);

        return CpanelAccount::create([
            'whm_server_id' => $server->id,
            'username' => 'alice',
            'domain' => 'alice.com',
            'partition' => 'home',
        ]);
    }

    public function test_valid_path_inside_user_home_is_allowed(): void
    {
        $account = $this->makeAccount();
        $service = app(SafeRestoreService::class);

        $normalized = $service->validatePathWithinHome($account, '/home/alice/public_html/wp-config.php');
        $this->assertSame('/home/alice/public_html/wp-config.php', $normalized);
    }

    public function test_path_traversal_outside_user_home_is_blocked_and_logged(): void
    {
        $account = $this->makeAccount();
        $service = app(SafeRestoreService::class);

        $this->expectException(PathTraversalException::class);

        try {
            $service->validatePathWithinHome($account, '/home/alice/public_html/../../../etc/shadow');
        } finally {
            $this->assertDatabaseHas('audit_logs', [
                'action' => 'restore.path_traversal_attempt',
                'severity' => 'critical',
            ]);
        }
    }

    public function test_null_byte_in_restore_path_is_blocked(): void
    {
        $account = $this->makeAccount();
        $service = app(SafeRestoreService::class);

        $this->expectException(PathTraversalException::class);
        $service->validatePathWithinHome($account, "/home/alice/public_html/index.php\0.jpg");
    }

    public function test_symlink_escaping_home_directory_quarantines_staging_and_aborts(): void
    {
        $account = $this->makeAccount();
        $staging = sys_get_temp_dir().DIRECTORY_SEPARATOR.'agy_restore_test_'.uniqid();
        mkdir($staging, 0700, true);
        file_put_contents($staging.DIRECTORY_SEPARATOR.'staged.txt', 'data');

        $service = app(SafeRestoreService::class);
        $evilSymlinkPath = $staging.DIRECTORY_SEPARATOR.'evil_link';
        $hasOsSymlink = @symlink('/etc/passwd', $evilSymlinkPath);

        $this->expectException(SymlinkEscapeException::class);

        try {
            if ($hasOsSymlink) {
                $service->scanStagingForEscapeSymlinks($staging, $account, '/home/alice');
            } else {
                $service->validateResolvedSymlinkTarget($staging, $evilSymlinkPath, '../../etc/passwd', $account, '/home/alice');
            }
        } finally {
            $this->assertDirectoryDoesNotExist($staging);
            $this->assertDatabaseHas('audit_logs', [
                'action' => 'restore.path_traversal_attempt',
                'severity' => 'critical',
            ]);
        }
    }
}
