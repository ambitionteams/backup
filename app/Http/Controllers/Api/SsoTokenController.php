<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SyncWhmAccountsJob;
use App\Models\CpanelAccount;
use App\Services\Auth\ZeroTrustSsoService;
use App\Services\Security\SecurityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SsoTokenController extends Controller
{
    public function __construct(
        private readonly ZeroTrustSsoService $ssoService,
        private readonly SecurityLogger $securityLogger
    ) {}

    /**
     * Mint a single-use, 60s-TTL, IP-bound SSO launch URL for a cPanel user (FR-5.1, SEC-4.1).
     */
    public function issueToken(Request $request): JsonResponse
    {
        $rawPayload = $request->getContent();
        $signature = (string) $request->header('X-Backup-Signature', '');

        if ($signature === '' || ! $this->ssoService->verifyHmacSignature($rawPayload, $signature)) {
            $this->securityLogger->log(
                action: 'sso.invalid_signature',
                actorType: 'whm_webhook',
                actorId: (string) $request->ip(),
                severity: 'warning',
                metadata: ['endpoint' => 'sso/token'],
                ipAddress: $request->ip(),
                writeFail2banLog: true
            );

            return response()->json(['error' => 'Invalid HMAC signature.'], 401);
        }

        $validated = $request->validate([
            'whm_server_id' => ['required', 'string'],
            'username' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{0,31}$/'],
            'client_ip' => ['required', 'ip'],
            'timestamp' => ['required', 'integer'],
        ]);

        if (abs(time() - (int) $validated['timestamp']) > 120) {
            return response()->json(['error' => 'Signed request timestamp expired.'], 401);
        }

        $account = CpanelAccount::query()
            ->where('whm_server_id', $validated['whm_server_id'])
            ->where('username', $validated['username'])
            ->first();

        if (! $account) {
            return response()->json(['error' => 'cPanel account not found.'], 404);
        }

        $minted = $this->ssoService->mintLaunchToken($account, $validated['client_ip']);

        return response()->json([
            'launch_url' => $minted['launch_url'],
            'expires_at' => $minted['expires_at'],
        ]);
    }

    /**
     * WHM account lifecycle webhook handler (triggers incremental account sync).
     */
    public function handleWebhook(Request $request): JsonResponse
    {
        $rawPayload = $request->getContent();
        $signature = (string) $request->header('X-Backup-Signature', '');

        if ($signature === '' || ! $this->ssoService->verifyHmacSignature($rawPayload, $signature)) {
            $this->securityLogger->log(
                action: 'sso.invalid_signature',
                actorType: 'whm_webhook',
                actorId: (string) $request->ip(),
                severity: 'warning',
                metadata: ['endpoint' => 'webhooks/whm'],
                ipAddress: $request->ip(),
                writeFail2banLog: true
            );

            return response()->json(['error' => 'Invalid webhook HMAC signature.'], 401);
        }

        $validated = $request->validate([
            'whm_server_id' => ['required', 'string', 'exists:whm_servers,id'],
            'event' => ['required', 'string', 'max:64'],
        ]);

        SyncWhmAccountsJob::dispatch($validated['whm_server_id']);

        return response()->json(['status' => 'queued', 'event' => $validated['event']]);
    }
}
