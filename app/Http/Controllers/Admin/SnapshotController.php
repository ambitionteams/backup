<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\PruneRetentionJob;
use App\Jobs\VerifySnapshotIntegrityJob;
use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\RestoreRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class SnapshotController extends Controller
{
    public function index(): View
    {
        $snapshots = BackupSnapshot::with(['cpanelAccount.whmServer', 'storageRepository'])
            ->orderByDesc('snapshot_time')
            ->paginate(20);

        $restores = RestoreRequest::with(['cpanelAccount', 'backupSnapshot', 'rollbackSnapshot'])
            ->latest()
            ->limit(15)
            ->get();

        return view('admin.snapshots.index', compact('snapshots', 'restores'));
    }

    public function verify(BackupSnapshot $snapshot): RedirectResponse
    {
        VerifySnapshotIntegrityJob::dispatch($snapshot->id);

        return back()->with('status', "Integrity checksum verification queued for snapshot [{$snapshot->short_id}].");
    }

    public function pruneAll(): RedirectResponse
    {
        $accounts = CpanelAccount::withTrashed()->get();
        foreach ($accounts as $account) {
            PruneRetentionJob::dispatch($account->id);
        }

        return back()->with('status', "7-day retention pruning queued for {$accounts->count()} account(s) with zero-data-loss safety floor.");
    }
}
