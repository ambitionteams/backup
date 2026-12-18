<?php

namespace App\Services\Domain;

use App\Models\CpanelAccount;
use App\Models\WhmServer;
use App\Services\Security\SecurityLogger;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AccountFilterService
{
    public const EXCLUSION_REASON = 'EXCEEDS_20GB_QUOTA_THRESHOLD';

    public function __construct(
        private readonly SecurityLogger $securityLogger
    ) {}

    /**
     * Pure domain evaluation of the >20GB account filtering rule (FR-2).
     *
     * @return array{eligible: bool, excluded_by_size: bool, reason: ?string, threshold_mb: int, override_active: bool}
     */
    public function evaluate(CpanelAccount $account, ?WhmServer $server = null): array
    {
        $server ??= $account->whmServer;
        $thresholdMb = (int) ($server?->account_size_limit_mb ?? config('backupserver.default_max_account_size_mb', 20480));
        $enforceLimit = $server?->enforce_size_limit ?? true;

        if ($account->trashed()) {
            return [
                'eligible' => false,
                'excluded_by_size' => false,
                'reason' => 'ACCOUNT_TERMINATED_OR_ORPHANED',
                'threshold_mb' => $thresholdMb,
                'override_active' => false,
            ];
        }

        if (! $enforceLimit) {
            return [
                'eligible' => true,
                'excluded_by_size' => false,
                'reason' => null,
                'threshold_mb' => $thresholdMb,
                'override_active' => false,
            ];
        }

        if ($account->disk_used_mb > $thresholdMb) {
            if ($account->allow_oversize_override) {
                return [
                    'eligible' => true,
                    'excluded_by_size' => true,
                    'reason' => self::EXCLUSION_REASON,
                    'threshold_mb' => $thresholdMb,
                    'override_active' => true,
                ];
            }

            return [
                'eligible' => false,
                'excluded_by_size' => true,
                'reason' => self::EXCLUSION_REASON,
                'threshold_mb' => $thresholdMb,
                'override_active' => false,
            ];
        }

        return [
            'eligible' => true,
            'excluded_by_size' => false,
            'reason' => null,
            'threshold_mb' => $thresholdMb,
            'override_active' => false,
        ];
    }

    /**
     * Evaluate and persist exclusion state, emitting audit & webhook alerts if newly crossed (FR-2.2).
     */
    public function enforceAndPersist(CpanelAccount $account, ?WhmServer $server = null, string $context = 'sync'): array
    {
        $wasExcluded = $account->is_excluded_by_size;
        $result = $this->evaluate($account, $server);

        $account->forceFill([
            'is_excluded_by_size' => $result['excluded_by_size'],
            'exclusion_reason' => $result['reason'],
        ])->save();

        if (! $result['eligible'] && $result['excluded_by_size'] && (! $wasExcluded || $context === 'pre_backup_guard')) {
            $this->securityLogger->log(
                action: 'account.oversize_excluded',
                actorType: 'system',
                actorId: $context,
                severity: 'warning',
                metadata: [
                    'cpanel_account_id' => $account->id,
                    'username' => $account->username,
                    'domain' => $account->domain,
                    'disk_used_mb' => $account->disk_used_mb,
                    'threshold_mb' => $result['threshold_mb'],
                    'reason' => $result['reason'],
                ],
                writeFail2banLog: false
            );

            $this->dispatchOversizeAlert($account, $result['threshold_mb']);
        }

        return $result;
    }

    private function dispatchOversizeAlert(CpanelAccount $account, int $thresholdMb): void
    {
        $webhook = config('backupserver.alert_webhook_url');
        if (! empty($webhook)) {
            try {
                Http::timeout(5)->post($webhook, [
                    'event' => 'account.oversize_excluded',
                    'username' => $account->username,
                    'domain' => $account->domain,
                    'disk_used_mb' => $account->disk_used_mb,
                    'threshold_mb' => $thresholdMb,
                    'timestamp' => now()->toIso8601String(),
                ]);
            } catch (\Throwable $e) {
                Log::warning('Failed to dispatch oversize webhook alert: '.$e->getMessage());
            }
        }
    }
}
