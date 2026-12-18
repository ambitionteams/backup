<?php

namespace App\Policies;

use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Services\Security\SecurityLogger;

class SnapshotPolicy
{
    public function __construct(
        private readonly SecurityLogger $securityLogger
    ) {}

    public function viewForAccount(CpanelAccount $authenticatedAccount, BackupSnapshot $snapshot): bool
    {
        return $this->verifyOwnership($authenticatedAccount, $snapshot, 'view');
    }

    public function restoreForAccount(CpanelAccount $authenticatedAccount, BackupSnapshot $snapshot): bool
    {
        return $this->verifyOwnership($authenticatedAccount, $snapshot, 'restore');
    }

    private function verifyOwnership(CpanelAccount $authenticatedAccount, BackupSnapshot $snapshot, string $ability): bool
    {
        if ($snapshot->cpanel_account_id === $authenticatedAccount->id) {
            return true;
        }

        $this->securityLogger->log(
            action: 'security.cross_account_access_attempt',
            actorType: 'sso_client',
            actorId: $authenticatedAccount->username,
            severity: 'critical',
            metadata: [
                'ability' => $ability,
                'authenticated_account_id' => $authenticatedAccount->id,
                'target_snapshot_id' => $snapshot->id,
                'target_account_id' => $snapshot->cpanel_account_id,
            ],
            writeFail2banLog: true
        );

        return false;
    }
}
