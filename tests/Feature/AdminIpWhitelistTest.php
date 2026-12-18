<?php

namespace Tests\Feature;

use App\Models\AdminAllowedIp;
use App\Models\User;
use App\Services\Security\AdminIpWhitelist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminIpWhitelistTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => 'secret-password-123',
            'role' => 'super_admin',
            'is_active' => true,
        ]);
    }

    public function test_login_page_opens_only_from_whitelisted_ip(): void
    {
        AdminAllowedIp::create(['cidr' => '198.51.100.7/32']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get('/login')
            ->assertStatus(403)
            ->assertSee('203.0.113.9');

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->get('/login')->assertOk();
    }

    public function test_admin_panel_follows_panel_whitelist_and_env_entries(): void
    {
        $admin = $this->admin();
        config(['backupserver.admin_allowed_cidrs' => ['10.20.0.0/16']]);
        AdminAllowedIp::create(['cidr' => '198.51.100.7/32']);

        $this->actingAs($admin)->withServerVariables(['REMOTE_ADDR' => '10.20.5.5'])->get('/admin/security/ips')->assertOk();
        $this->actingAs($admin)->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->get('/admin/security/ips')->assertOk();
        $this->actingAs($admin)->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->get('/admin/security/ips')->assertStatus(403);
    }

    public function test_admin_can_add_ip_and_cannot_lock_themselves_out(): void
    {
        $admin = $this->admin();
        $mine = AdminAllowedIp::create(['cidr' => '198.51.100.7/32']);
        $as = fn () => $this->actingAs($admin)->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);

        $as()->post('/admin/security/ips', ['cidr' => 'not-an-ip'])->assertSessionHasErrors('cidr');
        $as()->post('/admin/security/ips', ['cidr' => '0.0.0.0/0'])->assertSessionHasErrors('cidr');

        $as()->post('/admin/security/ips', ['cidr' => '203.0.113.0/24', 'label' => 'Office'])
            ->assertRedirect(route('admin.security.ips.index'));
        $this->assertDatabaseHas('admin_allowed_ips', ['cidr' => '203.0.113.0/24', 'label' => 'Office', 'added_by' => 'admin@example.test']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.ip_whitelist_added']);

        // Removing the only entry that matches the admin's own IP is refused.
        $as()->delete("/admin/security/ips/{$mine->id}")->assertSessionHasErrors('cidr');
        $this->assertDatabaseHas('admin_allowed_ips', ['id' => $mine->id]);

        // Removing another entry works.
        $office = AdminAllowedIp::where('cidr', '203.0.113.0/24')->first();
        $as()->delete("/admin/security/ips/{$office->id}")->assertRedirect(route('admin.security.ips.index'));
        $this->assertDatabaseMissing('admin_allowed_ips', ['id' => $office->id]);
    }

    public function test_artisan_command_whitelists_first_ip(): void
    {
        $this->artisan('admin:allow-ip', ['ip' => '198.51.100.7', '--label' => 'Office'])->assertSuccessful();
        $this->assertDatabaseHas('admin_allowed_ips', ['cidr' => '198.51.100.7/32', 'label' => 'Office']);

        $this->artisan('admin:allow-ip', ['ip' => 'garbage'])->assertFailed();
        $this->artisan('admin:allow-ip', ['--remove' => '198.51.100.7'])->assertSuccessful();
        $this->assertDatabaseCount('admin_allowed_ips', 0);
    }

    public function test_normalize_accepts_ips_and_sane_ranges_only(): void
    {
        $this->assertSame('198.51.100.7/32', AdminIpWhitelist::normalize(' 198.51.100.7 '));
        $this->assertSame('203.0.113.0/24', AdminIpWhitelist::normalize('203.0.113.0/24'));
        $this->assertSame('2001:db8::1/128', AdminIpWhitelist::normalize('2001:db8::1'));
        $this->assertNull(AdminIpWhitelist::normalize('0.0.0.0/0'));
        $this->assertNull(AdminIpWhitelist::normalize('10.0.0.0/4'));
        $this->assertNull(AdminIpWhitelist::normalize('999.1.1.1'));
        $this->assertNull(AdminIpWhitelist::normalize('1.2.3.4/abc'));
    }
}
