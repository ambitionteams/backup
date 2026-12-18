<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Security\IpCidrMatcher;
use App\Services\Security\SecurityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AdminLoginController extends Controller
{
    public function __construct(
        private readonly SecurityLogger $securityLogger
    ) {}

    public function showLoginForm(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
        ]);

        $throttleKey = Str::transliterate(Str::lower($credentials['email']).'|'.$request->ip());
        $ipThrottleKey = 'login_ip:'.$request->ip();

        if (RateLimiter::tooManyAttempts($ipThrottleKey, 15)) {
            $seconds = RateLimiter::availableIn($ipThrottleKey);
            $this->securityLogger->log(
                action: 'auth.ip_flood_blocked',
                actorType: 'anonymous',
                actorId: (string) $request->ip(),
                severity: 'critical',
                metadata: ['retry_after_seconds' => $seconds],
                ipAddress: $request->ip(),
                writeFail2banLog: true
            );

            return back()->withErrors([
                'email' => "Too many login attempts from this IP. Try again in {$seconds} seconds.",
            ])->onlyInput('email');
        }

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $this->securityLogger->log(
                action: 'auth.rate_limited',
                actorType: 'anonymous',
                actorId: $credentials['email'],
                severity: 'warning',
                metadata: ['retry_after_seconds' => $seconds],
                ipAddress: $request->ip(),
                writeFail2banLog: true
            );

            return back()->withErrors([
                'email' => "Too many failed login attempts. Try again in {$seconds} seconds.",
            ])->onlyInput('email');
        }

        // Strict parameterized Auth::attempt() via Eloquent UserProvider (SQLi-proof)
        if (! Auth::attempt([
            'email' => $credentials['email'],
            'password' => $credentials['password'],
            'is_active' => true,
        ], $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, 60);
            RateLimiter::hit($ipThrottleKey, 300);

            $this->securityLogger->log(
                action: 'auth.failed',
                actorType: 'anonymous',
                actorId: $credentials['email'],
                severity: 'warning',
                metadata: ['reason' => 'invalid_credentials'],
                ipAddress: $request->ip(),
                writeFail2banLog: true
            );

            return back()->withErrors([
                'email' => 'Invalid credentials or inactive administrator account.',
            ])->onlyInput('email');
        }

        $user = Auth::user();
        if (! empty($user->allowed_ips)) {
            $allowed = implode(',', (array) $user->allowed_ips);
            if (! IpCidrMatcher::matches((string) $request->ip(), $allowed)) {
                Auth::logout();
                $this->securityLogger->log(
                    action: 'auth.user_ip_blocked',
                    actorType: 'admin',
                    actorId: (string) $user->id,
                    severity: 'critical',
                    metadata: ['email' => $user->email],
                    ipAddress: $request->ip(),
                    writeFail2banLog: true
                );

                return back()->withErrors([
                    'email' => 'Login denied from unauthorized source IP.',
                ])->onlyInput('email');
            }
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        $this->securityLogger->log(
            action: 'auth.login_success',
            actorType: 'admin',
            actorId: (string) $user->id,
            severity: 'info',
            metadata: ['email' => $user->email],
            ipAddress: $request->ip()
        );

        return redirect()->intended(route('admin.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = Auth::user();
        if ($user) {
            $this->securityLogger->log(
                action: 'auth.logout',
                actorType: 'admin',
                actorId: (string) $user->id,
                severity: 'info',
                ipAddress: $request->ip()
            );
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
