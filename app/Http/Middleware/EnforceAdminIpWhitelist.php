<?php

namespace App\Http\Middleware;

use App\Services\Security\AdminIpWhitelist;
use App\Services\Security\SecurityLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin panel and its login page open only from whitelisted IPs
 * (IP Whitelist page, `php artisan admin:allow-ip`, or ADMIN_ALLOWED_CIDRS).
 */
class EnforceAdminIpWhitelist
{
    public function __construct(
        private readonly SecurityLogger $securityLogger,
        private readonly AdminIpWhitelist $whitelist,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $entries = $this->whitelist->entries();

        // Allow local testing/dev only when nothing is whitelisted AND environment is local/testing
        if ($entries === [] && app()->environment(['local', 'testing'])) {
            return $next($request);
        }

        $clientIp = (string) $request->ip();
        if (! $this->whitelist->allows($clientIp, $entries)) {
            $this->securityLogger->log(
                action: 'ip.blocked',
                actorType: 'anonymous',
                actorId: $clientIp,
                severity: 'warning',
                metadata: [
                    'path' => $request->path(),
                    'allowed_cidrs' => $entries,
                ],
                ipAddress: $clientIp,
                writeFail2banLog: true
            );

            abort(403, "Access denied: your IP {$clientIp} is not whitelisted.");
        }

        return $next($request);
    }
}
