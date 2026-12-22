<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\CpanelAccountController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\IpWhitelistController;
use App\Http\Controllers\Admin\SnapshotController;
use App\Http\Controllers\Admin\StorageRepositoryController;
use App\Http\Controllers\Admin\WhmServerController;
use App\Http\Controllers\Auth\AdminLoginController;
use App\Http\Controllers\Portal\RestorePortalController;
use App\Http\Controllers\Portal\SsoConsumeController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('admin.dashboard'));

// Hardened Admin Authentication (login page opens only from whitelisted IPs too)
Route::middleware(['guest', 'admin.ip'])->group(function (): void {
    Route::get('/login', [AdminLoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [AdminLoginController::class, 'login'])->name('login.attempt');
});
Route::post('/logout', [AdminLoginController::class, 'logout'])->middleware('auth')->name('logout');

// Zero-Trust Client SSO Entry Point (SEC-4)
Route::get('/sso/consume', [SsoConsumeController::class, 'consume'])->name('sso.consume');
Route::get('/sso/expired', [SsoConsumeController::class, 'expired'])->name('sso.expired');

// JetBackup-Style Client Self-Service Restore Portal (strictly scoped to single cpanel_account_id)
Route::prefix('portal')->name('portal.')->middleware(['account.scope'])->group(function (): void {
    Route::get('/', [RestorePortalController::class, 'index'])->name('index');
    Route::post('/backup-now', [RestorePortalController::class, 'triggerFullBackup'])->name('backup-now');
    Route::get('/snapshots/{snapshot}/files', [RestorePortalController::class, 'listFiles'])->name('snapshots.files');
    Route::post('/snapshots/{snapshot}/restore', [RestorePortalController::class, 'triggerRestore'])->name('snapshots.restore');
    Route::get('/snapshots/{snapshot}/download', [RestorePortalController::class, 'downloadManifest'])->name('snapshots.download');
    Route::post('/logout', [SsoConsumeController::class, 'logout'])->name('logout');
});

// Admin Control Plane (IP Whitelisted + Authenticated)
Route::prefix('admin')->name('admin.')->middleware(['auth', 'admin.ip'])->group(function (): void {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/servers', [WhmServerController::class, 'index'])->name('servers.index');
    Route::post('/servers', [WhmServerController::class, 'store'])->name('servers.store');
    Route::put('/servers/{server}', [WhmServerController::class, 'update'])->name('servers.update');
    Route::delete('/servers/{server}', [WhmServerController::class, 'destroy'])->name('servers.destroy');
    Route::post('/servers/{server}/test-connection', [WhmServerController::class, 'testConnection'])->name('servers.test');
    Route::post('/servers/{server}/health-check', [WhmServerController::class, 'healthCheck'])->name('servers.health');
    Route::post('/servers/{server}/sync', [WhmServerController::class, 'syncAccounts'])->name('servers.sync');
    Route::post('/servers/{server}/dispatch-backups', [WhmServerController::class, 'dispatchBackups'])->name('servers.dispatch');
    Route::post('/servers/{server}/reprovision', [WhmServerController::class, 'reprovision'])->name('servers.reprovision');
    Route::post('/servers/{server}/backup-job', [WhmServerController::class, 'configureBackups'])->name('servers.backup-job');

    Route::get('/repositories', [StorageRepositoryController::class, 'index'])->name('repositories.index');
    Route::post('/repositories', [StorageRepositoryController::class, 'store'])->name('repositories.store');
    Route::delete('/repositories/{repository}', [StorageRepositoryController::class, 'destroy'])->name('repositories.destroy');
    Route::post('/repositories/{repository}/test-connection', [StorageRepositoryController::class, 'testConnection'])->name('repositories.test');
    Route::post('/repositories/{repository}/reprovision', [StorageRepositoryController::class, 'reprovision'])->name('repositories.reprovision');

    Route::get('/accounts', [CpanelAccountController::class, 'index'])->name('accounts.index');
    Route::post('/accounts/{account}/override-oversize', [CpanelAccountController::class, 'overrideOversize'])->name('accounts.override');
    Route::post('/accounts/{account}/backup', [CpanelAccountController::class, 'triggerBackup'])->name('accounts.backup');
    Route::post('/accounts/{account}/sso-preview', [CpanelAccountController::class, 'launchSsoPreview'])->name('accounts.sso-preview');

    Route::get('/snapshots', [SnapshotController::class, 'index'])->name('snapshots.index');
    Route::post('/snapshots/{snapshot}/verify', [SnapshotController::class, 'verify'])->name('snapshots.verify');
    Route::post('/snapshots/prune-all', [SnapshotController::class, 'pruneAll'])->name('snapshots.prune-all');

    Route::get('/security/ips', [IpWhitelistController::class, 'index'])->name('security.ips.index');
    Route::post('/security/ips', [IpWhitelistController::class, 'store'])->name('security.ips.store');
    Route::delete('/security/ips/{entry}', [IpWhitelistController::class, 'destroy'])->name('security.ips.destroy');

    Route::get('/audit', [AuditLogController::class, 'index'])->name('audit.index');
    Route::get('/srs-pdf', [AuditLogController::class, 'downloadSrsPdf'])->name('srs.pdf');
});
