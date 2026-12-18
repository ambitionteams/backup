<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\DispatchServerBackupsJob;
use App\Jobs\ServerHealthCheckJob;
use App\Jobs\SyncWhmAccountsJob;
use App\Models\WhmServer;
use App\Services\Security\SecurityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WhmServerController extends Controller
{
    public function __construct(
        private readonly SecurityLogger $securityLogger
    ) {}

    public function index(): View
    {
        $servers = WhmServer::withCount('cpanelAccounts')->orderBy('name')->get();

        return view('admin.servers.index', compact('servers'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'hostname' => ['required', 'string', 'max:255', 'unique:whm_servers,hostname'],
            'ssh_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'whm_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'whm_username' => ['required', 'string', 'max:64'],
            'whm_token' => ['required', 'string', 'min:10'],
            'ssh_private_key' => ['required', 'string', 'min:30'],
            'ssh_runner_user' => ['required', 'string', 'max:64', 'not_in:root'],
            'allowed_ip_cidr' => ['required', 'string', 'max:255'],
            'backup_engine' => ['required', Rule::in(['restic', 'borg'])],
            'isolated_repo_prefix' => ['required', 'string', 'max:255', 'regex:/^[a-zA-Z0-9_\/-]+$/'],
            'max_load_threshold' => ['required', 'numeric', 'min:0.5', 'max:64'],
            'max_concurrent_backups' => ['required', 'integer', 'min:1', 'max:10'],
            'account_size_limit_mb' => ['required', 'integer', 'min:512'],
            'enforce_size_limit' => ['nullable', 'boolean'],
        ]);

        $server = WhmServer::create([
            'name' => $validated['name'],
            'hostname' => $validated['hostname'],
            'ssh_port' => $validated['ssh_port'],
            'whm_port' => $validated['whm_port'],
            'whm_username' => $validated['whm_username'],
            'encrypted_whm_token' => $validated['whm_token'],
            'encrypted_ssh_private_key' => $validated['ssh_private_key'],
            'ssh_runner_user' => $validated['ssh_runner_user'],
            'allowed_ip_cidr' => $validated['allowed_ip_cidr'],
            'status' => 'active',
            'backup_engine' => $validated['backup_engine'],
            'isolated_repo_prefix' => trim($validated['isolated_repo_prefix'], '/'),
            'max_load_threshold' => $validated['max_load_threshold'],
            'max_concurrent_backups' => $validated['max_concurrent_backups'],
            'account_size_limit_mb' => $validated['account_size_limit_mb'],
            'enforce_size_limit' => $request->boolean('enforce_size_limit', true),
        ]);

        $this->securityLogger->log(
            action: 'server.registered',
            actorType: 'admin',
            actorId: (string) auth()->id(),
            severity: 'info',
            metadata: ['whm_server_id' => $server->id, 'hostname' => $server->hostname]
        );

        return redirect()->route('admin.servers.index')
            ->with('status', "WHM Server [{$server->name}] registered with isolated prefix [{$server->isolated_repo_prefix}].");
    }

    public function update(Request $request, WhmServer $server): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'allowed_ip_cidr' => ['required', 'string', 'max:255'],
            'status' => ['required', Rule::in(['active', 'maintenance', 'unreachable'])],
            'backup_engine' => ['required', Rule::in(['restic', 'borg'])],
            'max_load_threshold' => ['required', 'numeric', 'min:0.5', 'max:64'],
            'max_concurrent_backups' => ['required', 'integer', 'min:1', 'max:10'],
            'account_size_limit_mb' => ['required', 'integer', 'min:512'],
            'enforce_size_limit' => ['nullable', 'boolean'],
            'whm_token' => ['nullable', 'string', 'min:10'],
            'ssh_private_key' => ['nullable', 'string', 'min:30'],
        ]);

        $payload = [
            'name' => $validated['name'],
            'allowed_ip_cidr' => $validated['allowed_ip_cidr'],
            'status' => $validated['status'],
            'backup_engine' => $validated['backup_engine'],
            'max_load_threshold' => $validated['max_load_threshold'],
            'max_concurrent_backups' => $validated['max_concurrent_backups'],
            'account_size_limit_mb' => $validated['account_size_limit_mb'],
            'enforce_size_limit' => $request->boolean('enforce_size_limit'),
        ];

        if (! empty($validated['whm_token'])) {
            $payload['encrypted_whm_token'] = $validated['whm_token'];
        }
        if (! empty($validated['ssh_private_key'])) {
            $payload['encrypted_ssh_private_key'] = $validated['ssh_private_key'];
        }

        $server->update($payload);

        $this->securityLogger->log(
            action: 'server.updated',
            actorType: 'admin',
            actorId: (string) auth()->id(),
            severity: 'info',
            metadata: ['whm_server_id' => $server->id, 'enforce_size_limit' => $payload['enforce_size_limit']]
        );

        return back()->with('status', "Server [{$server->name}] configuration updated.");
    }

    public function healthCheck(WhmServer $server): RedirectResponse
    {
        ServerHealthCheckJob::dispatch($server->id);

        return back()->with('status', "Health check queued for {$server->hostname} on maintenance queue.");
    }

    public function syncAccounts(WhmServer $server): RedirectResponse
    {
        SyncWhmAccountsJob::dispatch($server->id);

        return back()->with('status', "Account discovery sync queued for {$server->hostname}.");
    }

    public function dispatchBackups(WhmServer $server): RedirectResponse
    {
        DispatchServerBackupsJob::dispatch($server->id, true);

        return back()->with('status', "Immediate backup run queued for eligible accounts on {$server->hostname}.");
    }
}
