<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\RestoreRequest;
use App\Models\StorageRepository;
use App\Models\WhmServer;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        $stats = [
            'servers_total' => WhmServer::count(),
            'servers_active' => WhmServer::where('status', 'active')->count(),
            'accounts_total' => CpanelAccount::count(),
            'accounts_eligible' => CpanelAccount::where(function ($q): void {
                $q->where('is_excluded_by_size', false)->orWhere('allow_oversize_override', true);
            })->count(),
            'accounts_excluded_oversize' => CpanelAccount::where('is_excluded_by_size', true)
                ->where('allow_oversize_override', false)
                ->count(),
            'snapshots_24h_verified' => BackupSnapshot::where('status', 'verified')
                ->where('snapshot_time', '>=', now()->subDay())
                ->count(),
            'snapshots_24h_failed' => BackupSnapshot::where('status', 'failed')
                ->where('snapshot_time', '>=', now()->subDay())
                ->count(),
            'total_backup_bytes' => (int) BackupSnapshot::where('status', 'verified')->sum('size_bytes'),
            'repositories_count' => StorageRepository::where('is_active', true)->count(),
            'restores_pending' => RestoreRequest::whereIn('status', ['pending', 'rollback_snapshotting', 'staging', 'extracting'])->count(),
        ];

        $servers = WhmServer::withCount('cpanelAccounts')->orderBy('name')->get();
        $recentSnapshots = BackupSnapshot::with('cpanelAccount.whmServer')
            ->orderByDesc('snapshot_time')
            ->limit(10)
            ->get();
        $securityAlerts = AuditLog::whereIn('severity', ['warning', 'critical'])
            ->latest('created_at')
            ->limit(8)
            ->get();

        return view('admin.dashboard', compact('stats', 'servers', 'recentSnapshots', 'securityAlerts'));
    }
}
