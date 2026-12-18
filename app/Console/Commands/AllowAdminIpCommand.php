<?php

namespace App\Console\Commands;

use App\Models\AdminAllowedIp;
use App\Services\Security\AdminIpWhitelist;
use App\Services\Security\SecurityLogger;
use Illuminate\Console\Command;

/**
 * Server-side way in when the panel itself is closed to you: whitelist the first
 * IP after a fresh install, or a new IP after your provider changed it.
 */
class AllowAdminIpCommand extends Command
{
    protected $signature = 'admin:allow-ip
        {ip? : IP or range to whitelist, e.g. 203.0.113.7 or 203.0.113.0/24}
        {--label= : Note shown in the panel}
        {--remove= : Remove this IP or range instead}
        {--list : Show the whitelist}';

    protected $description = 'Whitelist an IP (or range) for the admin panel and login page';

    public function handle(AdminIpWhitelist $whitelist, SecurityLogger $logger): int
    {
        if ($this->option('remove') !== null) {
            $cidr = AdminIpWhitelist::normalize((string) $this->option('remove'));
            $deleted = $cidr ? AdminAllowedIp::where('cidr', $cidr)->delete() : 0;
            if (! $deleted) {
                $this->error('That IP is not in the whitelist.');

                return self::FAILURE;
            }
            $logger->log(action: 'admin.ip_whitelist_removed', actorType: 'cli', actorId: 'artisan', severity: 'warning', metadata: ['cidr' => $cidr]);
            $this->info("Removed {$cidr}.");

            return self::SUCCESS;
        }

        if ($this->option('list') || $this->argument('ip') === null) {
            $rows = AdminAllowedIp::orderBy('id')->get()->map(fn ($e) => [$e->cidr, $e->label, 'panel'])->all();
            foreach ($whitelist->envEntries() as $cidr) {
                $rows[] = [$cidr, '', '.env'];
            }
            $rows === []
                ? $this->warn('Whitelist is empty: nobody can open the admin panel. Run: php artisan admin:allow-ip YOUR.IP')
                : $this->table(['IP / range', 'Label', 'Source'], $rows);

            return self::SUCCESS;
        }

        $cidr = AdminIpWhitelist::normalize((string) $this->argument('ip'));
        if ($cidr === null) {
            $this->error('Not a valid IP or range (IPv4 ranges cannot be wider than /8).');

            return self::FAILURE;
        }

        $entry = AdminAllowedIp::firstOrCreate(['cidr' => $cidr], [
            'label' => $this->option('label') ?: 'Added with artisan',
            'added_by' => 'artisan',
        ]);

        if ($entry->wasRecentlyCreated) {
            $logger->log(action: 'admin.ip_whitelist_added', actorType: 'cli', actorId: 'artisan', severity: 'warning', metadata: ['cidr' => $cidr]);
        }

        $this->info($entry->wasRecentlyCreated ? "{$cidr} can now open the admin panel." : "{$cidr} is already whitelisted.");

        return self::SUCCESS;
    }
}
