<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AccountScopeMiddleware;
use App\Services\Auth\SsoAuthenticationException;
use App\Services\Auth\ZeroTrustSsoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SsoConsumeController extends Controller
{
    public function __construct(
        private readonly ZeroTrustSsoService $ssoService
    ) {}

    public function consume(Request $request): RedirectResponse
    {
        $token = (string) $request->query('token', '');
        if ($token === '') {
            abort(400, 'Missing SSO launch token.');
        }

        try {
            $result = $this->ssoService->consumeLaunchToken($token, (string) $request->ip());
        } catch (SsoAuthenticationException $e) {
            return redirect()->route('sso.expired')->with('sso_error', $e->getMessage());
        }

        $account = $result['account'];
        $ttlMinutes = (int) config('backupserver.sso.session_ttl_minutes', 30);

        $request->session()->regenerate();
        $request->session()->put([
            AccountScopeMiddleware::SESSION_ACCOUNT_KEY => $account->id,
            AccountScopeMiddleware::SESSION_IP_KEY => (string) $request->ip(),
            AccountScopeMiddleware::SESSION_EXPIRES_KEY => time() + ($ttlMinutes * 60),
            AccountScopeMiddleware::SESSION_JTI_KEY => $result['jti'],
        ]);

        return redirect()->route('portal.index');
    }

    public function expired(): View
    {
        return view('portal.expired');
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('sso.expired');
    }
}
