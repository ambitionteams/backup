<?php

namespace App\Policies;

use App\Models\CpanelAccount;
use App\Models\RestoreRequest;
use App\Services\Security\SecurityLogger;

class RestoreRequestPolicy
{
    public function __construct(
        private readonly SecurityLogger $securityLogger
    ) {}

    public function viewForAccount(CpanelAccount $authenticatedAccount, RestoreRequest $restoreRequest): bool
    {
        if ($restoreRequest->cpanel_account_id === $authenticatedAccount->id) {
            return true;
        }

        $this->securityLogger->log(
            action: 'security.cross_account_access_attempt',
            actorType: 'sso_client',
            actorId: $authenticatedAccount->username,
            severity: 'critical',
            metadata: [
                'authenticated_account_id' => $authenticatedAccount->id,
                'target_restore_request_id' => $restoreRequest->id,
                'target_account_id' => $restoreRequest->cpanel_account_id,
            ],
            writeFail2banLog: true
        );

        return false;
    }
}
