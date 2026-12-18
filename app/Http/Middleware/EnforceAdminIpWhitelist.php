<?php

namespace App\Http\Middleware;

use App\Services\Security\IpCidrMatcher;
use App\Services\Security\SecurityLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceAdminIpWhitelist
{
    public function __construct(
        private readonly SecurityLogger $securityLogger
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $cidrs = config('backupserver.admin_allowed_cidrs', []);

        // Allow local testing/dev only when explicitly empty AND environment is local/testing
        if (empty($cidrs) && app()->environment(['local', 'testing'])) {
            return $next($request);
        }

        $clientIp = (string) $request->ip();
        if (empty($cidrs) || ! IpCidrMatcher::matches($clientIp, implode(',', $cidrs))) {
            $this->securityLogger->log(
                action: 'ip.blocked',
                actorType: 'anonymous',
                actorId: $clientIp,
                severity: 'warning',
                metadata: [
                    'path' => $request->path(),
                    'allowed_cidrs' => $cidrs,
                ],
                ipAddress: $clientIp,
                writeFail2banLog: true
            );

            abort(403, 'Access denied: source IP is not in ADMIN_ALLOWED_CIDRS.');
        }

        return $next($request);
    }
}
