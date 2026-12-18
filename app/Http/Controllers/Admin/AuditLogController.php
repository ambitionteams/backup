<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AuditLogController extends Controller
{
    public function index(Request $request): View
    {
        $severity = (string) $request->query('severity', 'all');

        $query = AuditLog::query()->latest('created_at');
        if (in_array($severity, ['info', 'warning', 'critical'], true)) {
            $query->where('severity', $severity);
        }

        $logs = $query->paginate(30)->withQueryString();

        $securityLogPath = storage_path('logs/security.log');
        $securityTail = [];
        if (file_exists($securityLogPath)) {
            $lines = @file($securityLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $securityTail = array_reverse(array_slice($lines, -12));
        }

        return view('admin.audit.index', compact('logs', 'severity', 'securityTail'));
    }

    public function downloadSrsPdf(): BinaryFileResponse
    {
        $pdfPath = base_path('docs/SRS-Laravel-BackupServer.pdf');
        abort_unless(file_exists($pdfPath), 404, 'SRS PDF not generated yet.');

        return response()->download($pdfPath, 'SRS-Laravel-Multi-Server-cPanel-Restic-Backup-Dashboard.pdf');
    }
}
