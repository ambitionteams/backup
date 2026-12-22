<?php

namespace App\Jobs;

use App\Models\CpanelAccount;
use App\Models\StorageRepository;
use App\Models\WhmServer;
use App\Services\Domain\AccountFilterService;
use App\Services\Security\SecurityLogger;
use App\Services\Whm\WhmApiClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Str;

class SyncWhmAccountsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $whmServerId
    ) {
        $this->onQueue('maintenance');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping("sync:{$this->whmServerId}"))->dontRelease()->expireAfter(900)];
    }

    public function handle(
        WhmApiClient $whmApiClient,
        AccountFilterService $filterService,
        SecurityLogger $securityLogger
    ): void {
        $server = WhmServer::find($this->whmServerId);
        if (! $server) {
            return;
        }

        $defaultRepo = StorageRepository::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->first();

        $remoteAccounts = $whmApiClient->listAccounts($server);
        $activeUsernames = [];

        foreach ($remoteAccounts as $dto) {
            if ($dto['username'] === '') {
                continue;
            }
            $activeUsernames[] = $dto['username'];

            $remoteUuid = $dto['uuid'] ?? null;
            $remoteCreatedAt = $dto['created_at'] ?? null;

            $account = CpanelAccount::withTrashed()->firstOrNew([
                'whm_server_id' => $server->id,
                'username' => $dto['username'],
            ]);

            // Same username, different cPanel account (old one terminated, name reused):
            // the new client must start empty and never see the old client's backups.
            if ($account->exists && ! $account->identityMatches($remoteUuid, $remoteCreatedAt)) {
                $this->archiveReplacedAccount($account, $securityLogger);
                $account = new CpanelAccount([
                    'whm_server_id' => $server->id,
                    'username' => $dto['username'],
                ]);
            }

            if ($remoteUuid) {
                $account->cpanel_uuid = $remoteUuid;
            }
            if ($remoteCreatedAt) {
                $account->cpanel_created_at = $remoteCreatedAt;
            }

            if ($account->trashed()) {
                $account->restore();
            }

            // The destination chosen for this server applies to every account, including new ones.
            if ($server->storage_repository_id) {
                $account->storage_repository_id = $server->storage_repository_id;
            }

            if (! $account->exists) {
                $account->storage_repository_id ??= $defaultRepo?->id;
                // Generate dedicated per-account repository encryption key (SEC-0.1)
                $account->encrypted_repo_password = Str::random(40);
            }

            $account->fill([
                'domain' => $dto['domain'],
                'email' => $dto['email'],
                'partition' => $dto['partition'],
                'uid' => $dto['uid'],
                'gid' => $dto['gid'],
                'disk_used_mb' => $dto['disk_used_mb'],
                'disk_limit_mb' => $dto['disk_limit_mb'],
                'is_suspended' => $dto['is_suspended'],
            ]);
            $account->save();

            $decision = $filterService->enforceAndPersist($account, $server, 'sync');

            // Domains/DB list are only needed for accounts that are actually backed up;
            // skipping the rest keeps sync fast and light on shared hosting.
            if ($decision['eligible'] ?? false) {
                try {
                    $account->update([
                        'addon_domains' => $whmApiClient->listAddonDomains($server, $account->username),
                        'databases_meta' => $whmApiClient->listDatabases($server, $account->username),
                    ]);
                } catch (\Throwable) {
                    // Keep sync resilient even if a single account's UAPI fails
                }
            }

            unset($account, $decision);
        }
        unset($remoteAccounts);
        gc_collect_cycles();

        // Soft-delete orphaned / terminated cPanel accounts (FR-1.2)
        $orphaned = CpanelAccount::query()
            ->where('whm_server_id', $server->id)
            ->whereNotIn('username', $activeUsernames)
            ->get();

        foreach ($orphaned as $orphan) {
            $orphan->delete();
            $securityLogger->log(
                action: 'account.orphaned_soft_deleted',
                actorType: 'system',
                actorId: 'SyncWhmAccountsJob',
                severity: 'info',
                metadata: [
                    'whm_server_id' => $server->id,
                    'username' => $orphan->username,
                ]
            );
        }

        // Deleted in the panel while this sync ran: do not leave its accounts listed.
        if (! WhmServer::whereKey($server->id)->exists()) {
            $server->cpanelAccounts()->delete();

            return;
        }

        $server->update(['last_synced_at' => now()]);
    }

    /**
     * Move the old record out of the way: it keeps its snapshots and its repository
     * folder for the admin, but no longer answers to the username.
     */
    private function archiveReplacedAccount(CpanelAccount $old, SecurityLogger $securityLogger): void
    {
        $originalUsername = $old->username;

        $old->repo_dir = $old->repositoryDirectory();
        $old->username = $originalUsername.'.replaced.'.strtolower(Str::random(6));
        $old->saveQuietly();
        if (! $old->trashed()) {
            $old->delete();
        }

        $securityLogger->log(
            action: 'account.username_reused_old_record_archived',
            actorType: 'system',
            actorId: 'SyncWhmAccountsJob',
            severity: 'warning',
            metadata: [
                'whm_server_id' => $old->whm_server_id,
                'username' => $originalUsername,
                'archived_account_id' => $old->id,
                'archived_as' => $old->username,
            ]
        );
    }
}
