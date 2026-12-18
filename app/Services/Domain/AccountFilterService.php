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

    public const BELOW_MIN_REASON = 'BELOW_MINIMUM_SIZE_THRESHOLD';

    /** Back up only accounts up to the size threshold (SRS v1.1 default). */
    public const MODE_MAX = 'max';

    /** Back up only accounts larger than the size threshold. */
    public const MODE_MIN = 'min';

    /** Back up every account regardless of size. */
    public const MODE_ALL = 'all';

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

        $mode = $server?->size_filter_mode ?: self::MODE_MAX;

        // 'max': back up only accounts up to the threshold (SRS v1.1 FR-2)
        // 'min': back up only accounts larger than the threshold
        $outsideRange = match ($mode) {
            self::MODE_MIN => $account->disk_used_mb <= $thresholdMb,
            self::MODE_ALL => false,
            default => $account->disk_used_mb > $thresholdMb,
        };
        $reason = $mode === self::MODE_MIN ? self::BELOW_MIN_REASON : self::EXCLUSION_REASON;

        if ($outsideRange) {
            if ($account->allow_oversize_override) {
                return [
                    'eligible' => true,
                    'excluded_by_size' => true,
                    'reason' => $reason,
                    'threshold_mb' => $thresholdMb,
                    'override_active' => true,
                ];
            }

            return [
                'eligible' => false,
                'excluded_by_size' => true,
                'reason' => $reason,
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

        // Alert only for oversize exclusions; "too small" accounts are expected in 'min' mode.
        if (! $result['eligible'] && $result['reason'] === self::EXCLUSION_REASON && (! $wasExcluded || $context === 'pre_backup_guard')) {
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
