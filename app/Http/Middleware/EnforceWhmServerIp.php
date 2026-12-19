<?php

namespace App\Http\Middleware;

use App\Models\WhmServer;
use App\Services\Security\IpCidrMatcher;
use App\Services\Security\SecurityLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceWhmServerIp
{
    public function __construct(
        private readonly SecurityLogger $securityLogger
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $clientIp = (string) $request->ip();
        $allowed = WhmServer::query()
            // A slow/failed SSH health probe says nothing about the server's IP: keep the cPanel plugin working.
            ->pluck('allowed_ip_cidr')
            ->filter()
            ->all();

        $matched = false;
        foreach ($allowed as $cidr) {
            if (IpCidrMatcher::matches($clientIp, $cidr)) {
                $matched = true;
                break;
            }
        }

        if (! $matched) {
            $this->securityLogger->log(
                action: 'ip.blocked',
                actorType: 'whm_webhook',
                actorId: $clientIp,
                severity: 'warning',
                metadata: ['path' => $request->path()],
                ipAddress: $clientIp,
                writeFail2banLog: true
            );

            return response()->json([
                'error' => 'Forbidden: source IP does not match any registered WHM server CIDR.',
            ], 403);
        }

        return $next($request);
    }
}
