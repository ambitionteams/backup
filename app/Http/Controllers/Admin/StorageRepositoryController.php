<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\StorageRepository;
use App\Services\Security\SecurityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'driver' => ['required', Rule::in(['s3', 'b2', 'wasabi', 'minio', 'local_ssh'])],
            'bucket' => ['required', 'string', 'max:255'],
            'endpoint' => ['nullable', 'string', 'max:255'],
            'region' => ['required', 'string', 'max:64'],
            'base_path' => ['required', 'string', 'max:255', 'regex:/^[a-zA-Z0-9_\/-]+$/'],
            'ssh_host' => ['nullable', 'string', 'max:255'],
            'ssh_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'ssh_username' => ['nullable', 'string', 'max:64', 'not_in:root'],
            'access_key' => ['nullable', 'string', 'max:255'],
            'secret_key' => ['nullable', 'string', 'max:255'],
            'restic_password' => ['required', 'string', 'min:12'],
            'keep_within_days' => ['required', 'integer', 'min:7', 'max:365'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        if ($request->boolean('is_default')) {
            StorageRepository::query()->update(['is_default' => false]);
        }

        $repo = StorageRepository::create([
            'name' => $validated['name'],
            'driver' => $validated['driver'],
            'bucket' => $validated['bucket'],
            'endpoint' => $validated['endpoint'] ?? null,
            'region' => $validated['region'],
            'base_path' => trim($validated['base_path'], '/'),
            'ssh_host' => $validated['ssh_host'] ?? null,
            'ssh_port' => $validated['ssh_port'] ?? 22,
            'ssh_username' => $validated['ssh_username'] ?? 'backup-runner',
            'encrypted_access_key' => $validated['access_key'] ?? null,
            'encrypted_secret_key' => $validated['secret_key'] ?? null,
            'encrypted_restic_password' => $validated['restic_password'],
            'retention_policy' => [
                'keep_within_days' => (int) $validated['keep_within_days'],
                'keep_daily' => (int) $validated['keep_within_days'],
                'keep_weekly' => 4,
                'keep_monthly' => 3,
            ],
            'is_default' => $request->boolean('is_default'),
            'is_active' => true,
        ]);

        $this->securityLogger->log(
            action: 'repository.created',
            actorType: 'admin',
            actorId: (string) auth()->id(),
            severity: 'info',
            metadata: ['repository_id' => $repo->id, 'driver' => $repo->driver, 'base_path' => $repo->base_path]
        );

        return redirect()->route('admin.repositories.index')
            ->with('status', "Repository [{$repo->name}] saved. Isolated base path [{$repo->base_path}] prevents touching existing server backups.");
    }
}
