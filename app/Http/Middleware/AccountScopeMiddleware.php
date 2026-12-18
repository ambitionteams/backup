<?php

namespace App\Http\Middleware;

use App\Models\CpanelAccount;
use App\Services\Security\SecurityLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AccountScopeMiddleware
{
    public const SESSION_ACCOUNT_KEY = 'sso_cpanel_account_id';

    public const SESSION_IP_KEY = 'sso_bound_ip';

    public const SESSION_EXPIRES_KEY = 'sso_expires_at';

    public const SESSION_JTI_KEY = 'sso_jti';

    public function __construct(
        private readonly SecurityLogger $securityLogger
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $accountId = $request->session()->get(self::SESSION_ACCOUNT_KEY);
        $boundIp = $request->session()->get(self::SESSION_IP_KEY);
        $expiresAt = (int) $request->session()->get(self::SESSION_EXPIRES_KEY, 0);

        if (! $accountId || ! $boundIp || $expiresAt < time()) {
            $request->session()->forget([
                self::SESSION_ACCOUNT_KEY,
                self::SESSION_IP_KEY,
                self::SESSION_EXPIRES_KEY,
                self::SESSION_JTI_KEY,
            ]);

            return redirect()->route('sso.expired');
        }

        if (! hash_equals((string) $boundIp, (string) $request->ip())) {
            $this->securityLogger->log(
                action: 'sso.session_ip_hijack_blocked',
                actorType: 'sso_client',
                actorId: (string) $accountId,
                severity: 'critical',
                metadata: [
                    'bound_ip' => $boundIp,
                    'request_ip' => $request->ip(),
                ],
                ipAddress: $request->ip(),
                writeFail2banLog: true
            );

            $request->session()->invalidate();
            abort(403, 'SSO session IP mismatch.');
        }

        $account = CpanelAccount::with('whmServer', 'storageRepository')->find($accountId);
        if (! $account) {
            $request->session()->invalidate();
            abort(403, 'Scoped cPanel account not found.');
        }

        // Bind authenticated account to the request for downstream controllers and policies (SEC-0.2)
        $request->attributes->set('scoped_cpanel_account', $account);

        return $next($request);
    }
}
