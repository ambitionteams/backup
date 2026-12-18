<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SyncWhmAccountsJob;
use App\Models\CpanelAccount;
use App\Models\WhmServer;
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

        if ($signature === '' || ! $this->ssoService->verifyHmacSignature($rawPayload, $signature, $this->serverSecretFor($rawPayload))) {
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
            // Read by the root AdminBin from /var/cpanel/users/<user>; at least one is required.
            'account_uuid' => ['nullable', 'string', 'max:64', 'required_without:account_created_at'],
            'account_created_at' => ['nullable', 'integer', 'min:1', 'required_without:account_uuid'],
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

        $uuid = $validated['account_uuid'] ?? null;
        $createdAt = isset($validated['account_created_at']) ? (int) $validated['account_created_at'] : null;

        if (! $account->identityMatches($uuid, $createdAt)) {
            // The username now belongs to a different cPanel account than the one we
            // hold backups for. Refuse, and let a sync archive the old record.
            $this->securityLogger->log(
                action: 'sso.account_identity_mismatch',
                actorType: 'whm_server',
                actorId: (string) $validated['whm_server_id'],
                severity: 'critical',
                metadata: [
                    'username' => $validated['username'],
                    'cpanel_account_id' => $account->id,
                    'stored_uuid' => $account->cpanel_uuid,
                    'presented_uuid' => $uuid,
                    'stored_created_at' => $account->cpanel_created_at,
                    'presented_created_at' => $createdAt,
                ],
                ipAddress: $request->ip()
            );
            SyncWhmAccountsJob::dispatch($account->whm_server_id);

            return response()->json([
                'error' => 'Backups for this account are still being set up. Please try again later.',
            ], 409);
        }

        // First launch after an upgrade: remember who this account is.
        if ($uuid && ! $account->cpanel_uuid) {
            $account->cpanel_uuid = $uuid;
        }
        if ($createdAt && ! $account->cpanel_created_at) {
            $account->cpanel_created_at = $createdAt;
        }
        if ($account->isDirty()) {
            $account->save();
        }

        $minted = $this->ssoService->mintLaunchToken($account, $validated['client_ip']);

        return response()->json([
            'launch_url' => $minted['launch_url'],
            'expires_at' => $minted['expires_at'],
        ]);
    }

    /**
     * Servers set up by ServerAutoProvisioner sign with their own secret, so a
     * leaked secret from one WHM box cannot mint portal links for another server.
     * Servers without one fall back to the global SSO_HMAC_SECRET.
     */
    private function serverSecretFor(string $rawPayload): ?string
    {
        $serverId = json_decode($rawPayload, true)['whm_server_id'] ?? null;
        if (! is_string($serverId) || $serverId === '') {
            return null;
        }

        return WhmServer::find($serverId)?->encrypted_sso_secret;
    }

    /**
     * WHM account lifecycle webhook handler (triggers incremental account sync).
     */
    public function handleWebhook(Request $request): JsonResponse
    {
        $rawPayload = $request->getContent();
        $signature = (string) $request->header('X-Backup-Signature', '');

        if ($signature === '' || ! $this->ssoService->verifyHmacSignature($rawPayload, $signature, $this->serverSecretFor($rawPayload))) {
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
