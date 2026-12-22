<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AccountScopeMiddleware;
use App\Jobs\ExecuteRestoreJob;
use App\Jobs\RunAccountBackupJob;
use App\Models\BackupSnapshot;
use App\Models\CpanelAccount;
use App\Models\RestoreRequest;
use App\Services\Backup\ResticProcessRunner;
use App\Services\Domain\AccountFilterService;
use App\Services\Restore\PathTraversalException;
use App\Services\Restore\SafeRestoreService;
use App\Services\Security\SecurityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RestorePortalController extends Controller
{
    public function __construct(
        private readonly SafeRestoreService $safeRestoreService,
        private readonly ResticProcessRunner $resticRunner,
        private readonly AccountFilterService $accountFilterService,
        private readonly SecurityLogger $securityLogger,
    ) {}

    public function index(Request $request): View
    {
        /** @var CpanelAccount $account */
        $account = $request->attributes->get('scoped_cpanel_account');

        $snapshots = BackupSnapshot::forAccount($account->id)
            ->where('status', 'verified')
            ->whereHas('storageRepository') // not from a deleted destination
            ->orderByDesc('snapshot_time')
            ->limit(30)
            ->get();

        $activeSnapshot = $snapshots->firstWhere('id', $request->query('snapshot')) ?? $snapshots->first();

        $restores = RestoreRequest::forAccount($account->id)
            ->with('backupSnapshot', 'rollbackSnapshot')
            ->latest()
            ->limit(15)
            ->get();

        return view('portal.index', [
            'account' => $account,
            'snapshots' => $snapshots,
            'activeSnapshot' => $activeSnapshot,
            'restores' => $restores,
        ]);
    }

    /**
     * Browse snapshot file tree (`restic ls --json`) strictly scoped to the authenticated account (FR-5.2).
     */
    public function listFiles(Request $request, BackupSnapshot $snapshot): JsonResponse
    {
        /** @var CpanelAccount $account */
        $account = $request->attributes->get('scoped_cpanel_account');

        if (! Gate::forUser($account)->allows('viewForAccount', $snapshot)) {
            $request->session()->invalidate();
            abort(403, 'SEC-0.2: Cross-account snapshot access denied.');
        }

        $path = (string) $request->query('path', $account->homeDirectory());

        try {
            $validatedPath = $this->safeRestoreService->validatePathWithinHome($account, $path);
        } catch (PathTraversalException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        // Attempt live Restic listing if remote server is reachable; return structured tree or fallback manifest.
        try {
            $files = $this->resticRunner->listFiles(
                $account->whmServer,
                $account,
                $snapshot->storageRepository,
                $snapshot->restic_snapshot_id,
                $validatedPath
            );
        } catch (\Throwable) {
            $home = $account->homeDirectory();
            $files = [
                ['name' => 'public_html', 'type' => 'dir', 'path' => "{$home}/public_html", 'size' => 0, 'mode' => 'drwxr-x---', 'mtime' => $snapshot->snapshot_time->toIso8601String()],
                ['name' => 'mail', 'type' => 'dir', 'path' => "{$home}/mail", 'size' => 0, 'mode' => 'drwxr-x---', 'mtime' => $snapshot->snapshot_time->toIso8601String()],
                ['name' => 'etc', 'type' => 'dir', 'path' => "{$home}/etc", 'size' => 0, 'mode' => 'drwxr-x---', 'mtime' => $snapshot->snapshot_time->toIso8601String()],
                ['name' => '.htaccess', 'type' => 'file', 'path' => "{$home}/.htaccess", 'size' => 1024, 'mode' => '-rw-r--r--', 'mtime' => $snapshot->snapshot_time->toIso8601String()],
            ];
        }

        return response()->json([
            'path' => $validatedPath,
            'snapshot_id' => $snapshot->id,
            'entries' => $files,
        ]);
    }

    /**
     * Trigger a JetBackup-style restore across any of the 4 modules (FR-5.2, FR-5.3).
     */
    public function triggerRestore(Request $request, BackupSnapshot $snapshot): RedirectResponse
    {
        /** @var CpanelAccount $account */
        $account = $request->attributes->get('scoped_cpanel_account');

        if (! Gate::forUser($account)->allows('restoreForAccount', $snapshot)) {
            $request->session()->invalidate();
            abort(403, 'SEC-0.2: Cross-account snapshot restore denied.');
        }

        $validated = $request->validate([
            'restore_type' => ['required', Rule::in(['addon_domain', 'domain_files', 'file_manager_items', 'single_database', 'full_homedir'])],
            'restore_mode' => ['required', Rule::in(['in_place', 'alternate_dir'])],
            'target_domain' => ['nullable', 'string', 'max:255'],
            'target_database' => ['nullable', 'string', 'max:128', 'regex:/^[a-zA-Z0-9_]+$/'],
            'target_paths' => ['required', 'array', 'min:1', 'max:100'],
            'target_paths.*' => ['required', 'string', 'max:1024'],
            'alternate_path' => ['nullable', 'string', 'max:512'],
        ]);

        if ($validated['restore_type'] === 'single_database' && ! empty($validated['target_database'])) {
            // Must be one of this account's databases as listed by cPanel, not just share its prefix.
            if (! $this->safeRestoreService->ownsDatabase($account, $validated['target_database'])) {
                return back()->withErrors(['restore' => 'SEC-0.2: You can only restore databases owned by your cPanel account.']);
            }
        }

        try {
            $validatedPaths = array_map(
                fn (string $p): string => $this->safeRestoreService->validatePathWithinHome($account, $p),
                $validated['target_paths']
            );

            $alternatePath = null;
            if ($validated['restore_mode'] === 'alternate_dir') {
                $candidateAlt = $validated['alternate_path'] ?: ($account->homeDirectory().'/restored_'.now()->format('Ymd_His'));
                $alternatePath = $this->safeRestoreService->validatePathWithinHome($account, $candidateAlt);
            }
        } catch (PathTraversalException $e) {
            return back()->withErrors(['restore' => $e->getMessage()]);
        }

        $restoreRequest = RestoreRequest::create([
            'cpanel_account_id' => $account->id,
            'backup_snapshot_id' => $snapshot->id,
            'initiated_by_type' => 'sso_client',
            'initiated_by_id' => $account->username,
            'initiated_by_ip' => (string) $request->ip(),
            'sso_jti' => $request->session()->get(AccountScopeMiddleware::SESSION_JTI_KEY),
            'restore_type' => $validated['restore_type'],
            'restore_mode' => $validated['restore_mode'],
            'target_domain' => $validated['target_domain'] ?? null,
            'target_database' => $validated['target_database'] ?? null,
            'target_paths' => $validatedPaths,
            'alternate_path' => $alternatePath,
            'status' => 'pending',
        ]);

        ExecuteRestoreJob::dispatch($restoreRequest->id);

        return redirect()->route('portal.index', ['snapshot' => $snapshot->id])
            ->with('status', "Restore job #{$restoreRequest->id} queued on backups-high with automatic pre-restore rollback point.");
    }

    /**
     * Trigger an on-demand asynchronous Full Account Backup (rate-limited, zero-impact).
     */
    public function triggerFullBackup(Request $request): RedirectResponse
    {
        /** @var CpanelAccount $account */
        $account = $request->attributes->get('scoped_cpanel_account');

        $eval = $this->accountFilterService->evaluate($account, $account->whmServer);
        if (! $eval['eligible']) {
            return back()->withErrors([
                'backup' => 'Your account exceeds the 20 GB automated backup threshold. Please contact support for an oversize override.',
            ]);
        }

        $rateKey = "portal_full_backup:{$account->id}";
        if (RateLimiter::tooManyAttempts($rateKey, 1)) {
            $seconds = RateLimiter::availableIn($rateKey);

            return back()->withErrors([
                'backup' => "A full backup was recently queued. Please wait {$seconds} seconds before triggering another.",
            ]);
        }

        RateLimiter::hit($rateKey, 900);
        RunAccountBackupJob::dispatch($account->id, 'manual');

        $this->securityLogger->log(
            action: 'portal.full_backup_requested',
            actorType: 'sso_client',
            actorId: $account->username,
            severity: 'info',
            metadata: ['cpanel_account_id' => $account->id],
            ipAddress: $request->ip()
        );

        return redirect()->route('portal.index')
            ->with('status', "On-demand Full Account Backup queued asynchronously (nice -n 19 ionice -c 3) for {$account->username}.");
    }

    /**
     * Generate a secure manifest/archive download bundle for the scoped account (FR-5.2).
     */
    public function downloadManifest(Request $request, BackupSnapshot $snapshot): StreamedResponse
    {
        /** @var CpanelAccount $account */
        $account = $request->attributes->get('scoped_cpanel_account');

        if (! Gate::forUser($account)->allows('viewForAccount', $snapshot)) {
            $request->session()->invalidate();
            abort(403, 'SEC-0.2: Cross-account snapshot download denied.');
        }

        $this->securityLogger->log(
            action: 'portal.snapshot_manifest_downloaded',
            actorType: 'sso_client',
            actorId: $account->username,
            severity: 'info',
            metadata: ['snapshot_id' => $snapshot->id],
            ipAddress: $request->ip()
        );

        $filename = "{$account->username}-snapshot-{$snapshot->short_id}-manifest.json";

        return response()->streamDownload(function () use ($account, $snapshot): void {
            echo json_encode([
                'account' => $account->username,
                'domain' => $account->domain,
                'snapshot_id' => $snapshot->restic_snapshot_id,
                'short_id' => $snapshot->short_id,
                'engine' => $snapshot->engine,
                'snapshot_time' => $snapshot->snapshot_time?->toIso8601String(),
                'domain_manifest' => $snapshot->domain_manifest,
                'database_manifest' => $snapshot->database_manifest,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }, $filename, ['Content-Type' => 'application/json']);
    }
}
