<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ProvisionBackupVaultJob;
use App\Models\StorageRepository;
use App\Services\Provisioning\ServerAutoProvisioner;
use App\Services\Security\SecurityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class StorageRepositoryController extends Controller
{
    public function __construct(
        private readonly SecurityLogger $securityLogger
    ) {}

    public function index(): View
    {
        $repositories = StorageRepository::withCount(['accounts', 'snapshots'])->orderByDesc('is_default')->get();

        return view('admin.repositories.index', compact('repositories'));
    }

    /**
     * Admin gives only backup server IP + root username + root password.
     * Folder, disk, runner user, SSH key and encryption passphrase are created
     * automatically by ProvisionBackupVaultJob.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'ssh_host' => ['required', 'string', 'max:255', 'regex:/^[a-zA-Z0-9.\-]+$/'],
            'root_username' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z_][A-Za-z0-9._-]*$/'],
            'root_password' => ['required', 'string', 'max:255'],
            'path' => ['required', 'string', 'max:255'],
            'ssh_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
        ]);

        try {
            $path = ServerAutoProvisioner::assertSafeVaultPath($validated['path']);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['path' => $e->getMessage()]);
        }

        $host = strtolower(trim($validated['ssh_host']));
        if (StorageRepository::where('ssh_host', $host)->where('bucket', $path)->exists()) {
            return back()->withInput()->withErrors(['path' => "{$host}:{$path} is already a destination."]);
        }

        $makeDefault = ! StorageRepository::where('is_default', true)->exists();

        $repo = StorageRepository::create([
            'name' => ($validated['name'] ?? null) ?: "{$host}:{$path}",
            'driver' => 'local_ssh',
            'bucket' => $path,
            'region' => 'local',
            'base_path' => 'backupguard',
            'ssh_host' => $host,
            'ssh_port' => $validated['ssh_port'] ?? 22,
            'ssh_username' => $validated['root_username'],
            'encrypted_ssh_password' => $validated['root_password'],
            // Restic encryption passphrase: random, stored AES-256 encrypted, never shown in forms
            'encrypted_restic_password' => Str::random(48),
            'retention_policy' => [
                'keep_within_days' => 7,
                'keep_daily' => 7,
                'keep_weekly' => 4,
                'keep_monthly' => 3,
            ],
            'is_default' => $makeDefault,
            'is_active' => true,
            'provisioning_status' => 'pending',
        ]);

        ProvisionBackupVaultJob::dispatch($repo->id);

        $this->securityLogger->log(
            action: 'repository.created',
            actorType: 'admin',
            actorId: (string) auth()->id(),
            severity: 'info',
            metadata: ['repository_id' => $repo->id, 'driver' => $repo->driver, 'ssh_host' => $host]
        );

        return redirect()->route('admin.repositories.index')
            ->with('status', "Destination {$host}:{$path} added. Setup is running in the background; refresh in a minute.");
    }

    public function reprovision(Request $request, StorageRepository $repository): RedirectResponse
    {
        $validated = $request->validate([
            'root_password' => ['required', 'string', 'max:255'],
            'root_username' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z_][A-Za-z0-9._-]*$/'],
        ]);

        $repository->update([
            'ssh_username' => $validated['root_username'] ?: 'root',
            'encrypted_ssh_password' => $validated['root_password'],
            'provisioning_status' => 'pending',
        ]);

        ProvisionBackupVaultJob::dispatch($repository->id);

        return back()->with('status', "Setup restarted for {$repository->ssh_host}.");
    }
    /**
     * Test the destination login right now (no queue) and show the result.
     */
    public function testConnection(StorageRepository $repository, ServerAutoProvisioner $provisioner): RedirectResponse
    {
        if (! $repository->ssh_host) {
            return back()->withErrors(['test' => "{$repository->name} is not an SSH destination."]);
        }

        try {
            $lines = $provisioner->testConnection(
                (string) $repository->ssh_host,
                (int) ($repository->ssh_port ?: 22),
                (string) ($repository->ssh_username ?: 'root'),
                $repository->encrypted_ssh_password,
                $repository->encrypted_ssh_private_key,
                rtrim((string) $repository->bucket, '/')
            );
        } catch (\Throwable $e) {
            return back()->withErrors(['test' => "Connection test for {$repository->ssh_host} failed: {$e->getMessage()}"]);
        }

        return back()->with('status', "Connection test for {$repository->ssh_host} passed. ".implode(' ', $lines));
    }
}
