<?php

namespace App\Services\Auth;

use App\Models\CpanelAccount;
use App\Models\WhmServer;
use App\Services\Security\SecurityLogger;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ZeroTrustSsoService
{
    public function __construct(
        private readonly SecurityLogger $securityLogger
    ) {}

    /**
     * Verify server-to-server HMAC-SHA256 signature from WHM/cPanel plugin (FR-5.1).
     */
    public function verifyHmacSignature(string $payloadJson, string $providedSignature, ?string $secret = null): bool
    {
        $secret = $secret ?: (string) config('backupserver.sso.hmac_secret');
        $expected = hash_hmac('sha256', $payloadJson, $secret);

        return hash_equals($expected, $providedSignature);
    }

    public function signHmacPayload(string $payloadJson): string
    {
        return hash_hmac('sha256', $payloadJson, (string) config('backupserver.sso.hmac_secret'));
    }

    /**
     * Mint a single-use, IP-bound, 60-second TTL JWT (SEC-4.1).
     *
     * @return array{token: string, jti: string, expires_at: int, launch_url: string}
     */
    public function mintLaunchToken(CpanelAccount $account, string $clientIp): array
    {
        $now = time();
        $ttl = (int) config('backupserver.sso.token_ttl_seconds', 60);
        $jti = (string) Str::uuid();

        $claims = [
            'iss' => config('app.url'),
            'sub' => "{$account->whm_server_id}:{$account->username}",
            'ip' => $clientIp,
            'jti' => $jti,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttl,
        ];

        $algo = (string) config('backupserver.sso.jwt_algo', 'HS256');
        $key = $this->signingKey($algo);
        $jwt = JWT::encode($claims, $key, $algo);

        $this->securityLogger->log(
            action: 'sso.token_minted',
            actorType: 'whm_server',
            actorId: $account->whm_server_id,
            severity: 'info',
            metadata: [
                'cpanel_account_id' => $account->id,
                'username' => $account->username,
                'client_ip' => $clientIp,
                'jti' => $jti,
            ],
            ipAddress: $clientIp
        );

        return [
            'token' => $jwt,
            'jti' => $jti,
            'expires_at' => $now + $ttl,
            'launch_url' => route('sso.consume', ['token' => $jwt]),
        ];
    }

    /**
     * Consume and invalidate a single-use SSO JWT (SEC-4.2).
     * Enforces signature validity, expiration, IP match, and atomic Redis SETNX / Cache::add replay guard.
     *
     * @return array{account: CpanelAccount, jti: string}
     */
    public function consumeLaunchToken(string $jwt, string $requestIp): array
    {
        $algo = (string) config('backupserver.sso.jwt_algo', 'HS256');

        try {
            $decoded = (array) JWT::decode($jwt, new Key($this->verifyingKey($algo), $algo));
        } catch (\Throwable $e) {
            $this->securityLogger->log(
                action: 'sso.invalid_signature',
                actorType: 'anonymous',
                actorId: $requestIp,
                severity: 'warning',
                metadata: ['error' => $e->getMessage()],
                ipAddress: $requestIp,
                writeFail2banLog: true
            );

            throw new SsoAuthenticationException('Invalid or expired SSO token.', 0, $e);
        }

        $sub = (string) ($decoded['sub'] ?? '');
        $tokenIp = (string) ($decoded['ip'] ?? '');
        $jti = (string) ($decoded['jti'] ?? '');

        if ($sub === '' || $tokenIp === '' || $jti === '' || ! str_contains($sub, ':')) {
            throw new SsoAuthenticationException('Malformed SSO token claims.');
        }

        // Strict IP binding check (SEC-4.2)
        if (! hash_equals($tokenIp, $requestIp)) {
            $this->securityLogger->log(
                action: 'sso.ip_mismatch',
                actorType: 'anonymous',
                actorId: $sub,
                severity: 'critical',
                metadata: [
                    'expected_ip' => $tokenIp,
                    'actual_ip' => $requestIp,
                    'jti' => $jti,
                ],
                ipAddress: $requestIp,
                writeFail2banLog: true
            );

            throw new SsoAuthenticationException('Client IP mismatch for SSO session.');
        }

        // Atomic single-use replay protection (Redis SETNX sso_jti:{jti} 1 EX 120)
        $consumed = Cache::add("sso_jti:{$jti}", 1, 120);
        if (! $consumed) {
            $this->securityLogger->log(
                action: 'sso.replay_attempt',
                actorType: 'anonymous',
                actorId: $sub,
                severity: 'critical',
                metadata: ['jti' => $jti],
                ipAddress: $requestIp,
                writeFail2banLog: true
            );

            throw new SsoAuthenticationException('SSO token has already been consumed (replay blocked).');
        }

        [$serverId, $username] = explode(':', $sub, 2);

        $server = WhmServer::find($serverId);
        $account = CpanelAccount::query()
            ->where('whm_server_id', $serverId)
            ->where('username', $username)
            ->first();

        if (! $server || ! $account) {
            throw new SsoAuthenticationException('Target cPanel account does not exist or is archived.');
        }

        $this->securityLogger->log(
            action: 'sso.consumed',
            actorType: 'sso_client',
            actorId: $account->username,
            severity: 'info',
            metadata: [
                'cpanel_account_id' => $account->id,
                'jti' => $jti,
            ],
            ipAddress: $requestIp
        );

        return [
            'account' => $account,
            'jti' => $jti,
        ];
    }

    private function signingKey(string $algo): string
    {
        if (str_starts_with($algo, 'RS')) {
            $path = (string) config('backupserver.sso.jwt_private_key_path');
            if ($path !== '' && is_readable($path)) {
                return (string) file_get_contents($path);
            }
        }

        return (string) config('backupserver.sso.jwt_secret');
    }

    private function verifyingKey(string $algo): string
    {
        if (str_starts_with($algo, 'RS')) {
            $path = (string) config('backupserver.sso.jwt_public_key_path');
            if ($path !== '' && is_readable($path)) {
                return (string) file_get_contents($path);
            }
        }

        return (string) config('backupserver.sso.jwt_secret');
    }
}
