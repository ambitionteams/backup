<?php

namespace App\Services\Security;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SecurityLogger
{
    public function log(
        string $action,
        string $actorType = 'system',
        string $actorId = 'system',
        string $severity = 'info',
        array $metadata = [],
        ?string $ipAddress = null,
        ?string $userAgent = null,
        bool $writeFail2banLog = false
    ): AuditLog {
        $request = app()->bound('request') ? request() : null;
        $ip = $ipAddress ?? ($request instanceof Request ? $request->ip() : null);
        $ua = $userAgent ?? ($request instanceof Request ? substr((string) $request->userAgent(), 0, 500) : null);

        $audit = AuditLog::create([
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'severity' => $severity,
            'ip_address' => $ip,
            'user_agent' => $ua,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);

        if ($writeFail2banLog || in_array($severity, ['warning', 'critical'], true)) {
            $payload = [
                'event' => $action,
                'severity' => $severity,
                'client_ip' => $ip ?? '0.0.0.0',
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'metadata' => $metadata,
                'timestamp' => now()->toIso8601String(),
            ];

            Log::channel('security')->{$severity === 'critical' ? 'critical' : 'warning'}(
                $action,
                $payload
            );
        }

        return $audit;
    }
}
