<?php

namespace App\Services\Security;

use App\Models\AdminAllowedIp;
use Illuminate\Support\Facades\Schema;

/**
 * Who may open the admin panel and its login page: the IPs saved from the
 * dashboard (IP Whitelist page / `php artisan admin:allow-ip`) plus any
 * ADMIN_ALLOWED_CIDRS from .env.
 */
class AdminIpWhitelist
{
    /**
     * @return list<string>
     */
    public function envEntries(): array
    {
        return array_values(array_filter(array_map(
            'trim',
            (array) config('backupserver.admin_allowed_cidrs', [])
        )));
    }

    /**
     * @return list<string>
     */
    public function databaseEntries(): array
    {
        // Before the migration has run (fresh deploy) the table does not exist yet.
        if (! Schema::hasTable('admin_allowed_ips')) {
            return [];
        }

        return AdminAllowedIp::query()->orderBy('id')->pluck('cidr')->all();
    }

    /**
     * @return list<string>
     */
    public function entries(): array
    {
        return array_values(array_unique([...$this->envEntries(), ...$this->databaseEntries()]));
    }

    public function allows(string $ip, ?array $entries = null): bool
    {
        $entries ??= $this->entries();

        return $entries !== [] && IpCidrMatcher::matches($ip, implode(',', $entries));
    }

    /**
     * Turn "203.0.113.7", "203.0.113.0/24" or an IPv6 address/range into a canonical
     * entry, or null if it is not a valid IP or range. Ranges wider than /8 (IPv4) or
     * /32 (IPv6) are refused, so nobody whitelists half the internet by mistake.
     */
    public static function normalize(string $input): ?string
    {
        $input = trim($input);
        if ($input === '') {
            return null;
        }

        [$ip, $bits] = str_contains($input, '/') ? explode('/', $input, 2) : [$input, null];

        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        $ip = (string) inet_ntop($packed);
        $isV4 = strlen($packed) === 4;
        $max = $isV4 ? 32 : 128;
        $min = $isV4 ? 8 : 32;

        if ($bits === null) {
            return "{$ip}/{$max}";
        }
        if (! ctype_digit($bits) || (int) $bits < $min || (int) $bits > $max) {
            return null;
        }

        return "{$ip}/".(int) $bits;
    }
}
