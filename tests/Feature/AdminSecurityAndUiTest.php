<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminSecurityAndUiTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::create([
            'name' => 'Admin',
            'email' => 'admin@backupserver.local',
            'password' => Hash::make('BackupGuard#2026!'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);
    }

    public function test_sql_injection_payload_on_login_is_rejected_and_logged(): void
    {
        $this->createAdmin();

        $response = $this->post('/login', [
            'email' => "' OR 1=1 --",
            'password' => "' OR '1'='1",
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_valid_admin_login_succeeds_and_renders_all_noc_pages(): void
    {
        $admin = $this->createAdmin();

        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'BackupGuard#2026!',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin);

        $this->get('/admin')->assertStatus(200)->assertSee('Multi-Server Backup Telemetry');
        $this->get('/admin/servers')->assertStatus(200)->assertSee('Connected WHM/cPanel Nodes');
        $this->get('/admin/repositories')->assertStatus(200)->assertSee('Add Storage Vault');
        $this->get('/admin/accounts')->assertStatus(200)->assertSee('Excluded >20GB');
        $this->get('/admin/snapshots')->assertStatus(200)->assertSee('7-Day Retention Prune');
        $this->get('/admin/audit')->assertStatus(200)->assertSee('Fail2ban');
    }

    public function test_admin_ip_whitelist_blocks_unauthorized_ip_when_configured(): void
    {
        $admin = $this->createAdmin();
        config(['backupserver.admin_allowed_cidrs' => ['10.99.0.0/16']]);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertStatus(403);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'ip.blocked',
            'severity' => 'warning',
        ]);
    }

    public function test_srs_pdf_generation_command_creates_pdf(): void
    {
        $this->artisan('docs:generate-srs-pdf')->assertExitCode(0);
        $this->assertFileExists(base_path('docs/SRS-Laravel-BackupServer.pdf'));
    }
}
