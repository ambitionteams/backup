<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RunAccountBackupJob;
use App\Models\CpanelAccount;
use App\Services\Auth\ZeroTrustSsoService;
use App\Services\Security\SecurityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CpanelAccountController extends Controller
{
    public function __construct(
        private readonly SecurityLogger $securityLogger,
        private readonly ZeroTrustSsoService $ssoService,
    ) {}

    public function index(Request $request): View
    {
        $validated = $request->validate([
            'filter' => ['nullable', 'string', 'in:all,excluded,override,eligible,orphaned,failed,in_progress'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $filter = (string) ($validated['filter'] ?? 'all');
        $search = trim((string) ($validated['q'] ?? ''));

        $query = CpanelAccount::with(['whmServer', 'storageRepository'])
            ->withCount('snapshots');

        if ($filter === 'excluded') {
            $query->where('is_excluded_by_size', true)->where('allow_oversize_override', false);
        } elseif ($filter === 'override') {
            $query->where('allow_oversize_override', true);
        } elseif ($filter === 'eligible') {
            $query->where(function ($q): void {
                $q->where('is_excluded_by_size', false)->orWhere('allow_oversize_override', true);
            });
        } elseif ($filter === 'orphaned') {
            $query->onlyTrashed();
        } elseif ($filter === 'failed') {
            $query->where('last_backup_status', 'failed');
        } elseif ($filter === 'in_progress') {
            $query->whereIn('last_backup_status', ['queued', 'running', 'waiting']);
        }

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(function ($q) use ($escaped): void {
                $q->where('username', 'like', "%{$escaped}%")
                    ->orWhere('domain', 'like', "%{$escaped}%");
            });
        }

        $accounts = $query->orderBy('username')->paginate(20)->withQueryString();

        return view('admin.accounts.index', compact('accounts', 'filter', 'search'));
    }

    public function overrideOversize(Request $request, CpanelAccount $account): RedirectResponse
    {
        $validated = $request->validate([
            'allow_oversize_override' => ['required', 'boolean'],
            'justification' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $allow = (bool) $validated['allow_oversize_override'];
        $account->update([
            'allow_oversize_override' => $allow,
            'oversize_override_reason' => $validated['justification'],
            'oversize_override_by' => auth()->user()?->email ?? 'admin',
        ]);

        $this->securityLogger->log(
            action: $allow ? 'account.oversize_override_enabled' : 'account.oversize_override_revoked',
            actorType: 'admin',
            actorId: (string) auth()->id(),
            severity: 'warning',
            metadata: [
                'cpanel_account_id' => $account->id,
                'username' => $account->username,
                'disk_used_mb' => $account->disk_used_mb,
                'justification' => $validated['justification'],
            ]
        );

        return back()->with('status', "Oversize override updated for {$account->username} and logged to immutable audit trail.");
    }

    public function triggerBackup(CpanelAccount $account): RedirectResponse
    {
        if (! $account->isEligibleForBackup()) {
            return back()->withErrors([
                'backup' => "Account {$account->username} exceeds the 20 GB threshold ({$account->disk_used_mb} MB) and has no oversize override.",
            ]);
        }

        if ($account->last_backup_status !== 'running') {
            $account->update(['last_backup_status' => 'queued', 'last_backup_error' => null]);
        }
        RunAccountBackupJob::dispatch($account->id, 'manual');

        return back()->with('status', "Manual backup queued on backups-high for {$account->username}.");
    }

    public function launchSsoPreview(Request $request, CpanelAccount $account): RedirectResponse
    {
        $minted = $this->ssoService->mintLaunchToken($account, (string) $request->ip());

        return redirect()->away($minted['launch_url']);
    }
}
