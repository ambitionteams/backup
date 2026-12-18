@extends('layouts.admin')

@section('title', 'WHM Servers')
@section('header', 'Multi-Server WHM Fleet Management')

@section('content')
    <div x-data="{ showAdd: false }" class="space-y-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <h2 class="text-base font-bold text-slate-900">Connected WHM/cPanel Nodes</h2>
                <p class="text-xs text-slate-500">
                    Each node writes to an isolated prefix so existing backups on your backup server (e.g. 15–20 existing cPanel accounts) are never touched.
                </p>
            </div>
            <button @click="showAdd = !showAdd" class="noc-btn-primary">
                <i data-lucide="plus" class="w-4 h-4"></i>
                Onboard WHM Server
            </button>
        </div>

        <!-- Add WHM Server Form -->
        <div x-show="showAdd" x-cloak class="noc-card p-6 border-blue-200 bg-blue-50/20">
            <h3 class="text-sm font-bold text-slate-900 mb-4">Register New WHM Server (Encrypted Credentials + Isolated Prefix)</h3>
            <form method="POST" action="{{ route('admin.servers.store') }}" class="grid grid-cols-1 md:grid-cols-3 gap-4">
                @csrf
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Display Name</label>
                    <input type="text" name="name" required class="noc-input" placeholder="WHM Production Node 03">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Hostname (FQDN)</label>
                    <input type="text" name="hostname" required class="noc-input" placeholder="whm03.example.com">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Allowed Source IP / CIDR</label>
                    <input type="text" name="allowed_ip_cidr" required class="noc-input" placeholder="203.0.113.10/32">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">WHM API Port</label>
                    <input type="number" name="whm_port" value="2087" required class="noc-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">SSH Port</label>
                    <input type="number" name="ssh_port" value="22" required class="noc-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">WHM Username</label>
                    <input type="text" name="whm_username" value="root" required class="noc-input">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Non-Root SSH Runner User (SEC-3.1)</label>
                    <input type="text" name="ssh_runner_user" value="backup-runner" required class="noc-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Backup Engine</label>
                    <select name="backup_engine" class="noc-input">
                        <option value="restic">Restic (SHA-256 + AES-256)</option>
                        <option value="borg">BorgBackup (BLAKE2b + zstd)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Isolated Repo Prefix (Protects Existing Backups)</label>
                    <input type="text" name="isolated_repo_prefix" required class="noc-input" placeholder="servers/whm03">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Max 1m Load Threshold</label>
                    <input type="number" step="0.1" name="max_load_threshold" value="4.0" required class="noc-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Max Concurrent Backups</label>
                    <input type="number" name="max_concurrent_backups" value="2" required class="noc-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Account Size Threshold (MB, 20480 = 20GB)</label>
                    <input type="number" name="account_size_limit_mb" value="20480" required class="noc-input">
                    <label class="inline-flex items-center gap-2 mt-2 text-xs text-slate-600">
                        <input type="checkbox" name="enforce_size_limit" value="1" checked class="rounded bg-white border-slate-300 text-blue-600">
                        <span>Auto-exclude accounts exceeding limit (FR-2)</span>
                    </label>
                </div>

                <div class="md:col-span-3">
                    <label class="block text-xs font-semibold text-slate-700 mb-1">WHM API v1 Token (AES-256 Encrypted at Rest)</label>
                    <input type="password" name="whm_token" required class="noc-input" placeholder="Paste WHM API Token">
                </div>

                <div class="md:col-span-3">
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Dedicated SSH Private Key (backup-runner)</label>
                    <textarea name="ssh_private_key" rows="4" required class="noc-input font-mono text-xs" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"></textarea>
                </div>

                <div class="md:col-span-3 flex justify-end gap-3">
                    <button type="button" @click="showAdd = false" class="noc-btn-secondary">Cancel</button>
                    <button type="submit" class="noc-btn-primary">Save &amp; Encrypt Credentials</button>
                </div>
            </form>
        </div>

        <!-- Servers List -->
        <div class="grid grid-cols-1 gap-4">
            @foreach($servers as $server)
                <div class="noc-card p-5 space-y-4">
                    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center gap-2.5">
                                <span class="h-2.5 w-2.5 rounded-full {{ $server->status === 'active' ? 'bg-emerald-500' : ($server->status === 'maintenance' ? 'bg-amber-500' : 'bg-rose-500') }}"></span>
                                <h3 class="text-base font-bold text-slate-900">{{ $server->name }}</h3>
                                <span class="px-2 py-0.5 rounded-md text-[11px] font-mono font-semibold bg-blue-50 text-blue-700 border border-blue-200 uppercase">{{ $server->backup_engine }}</span>
                                <span class="px-2 py-0.5 rounded-md text-[11px] font-mono font-semibold {{ $server->enforce_size_limit ? 'bg-amber-50 text-amber-700 border border-amber-200' : 'bg-emerald-50 text-emerald-700 border border-emerald-200' }}">
                                    {{ $server->enforce_size_limit ? 'Cap: '.round($server->account_size_limit_mb / 1024, 1).' GB' : 'All Sizes Allowed' }}
                                </span>
                            </div>
                            <div class="text-xs font-mono text-slate-500">
                                {{ $server->hostname }}:{{ $server->whm_port }} · SSH {{ $server->ssh_runner_user }}:{{ $server->ssh_port }} · Isolated Prefix: <span class="text-slate-800 font-semibold">{{ $server->isolated_repo_prefix }}</span>
                            </div>
                            <div class="text-[11px] text-slate-500">
                                Restic: {{ $server->restic_version ?? 'pending probe' }} · Borg: {{ $server->borg_version ?? 'pending probe' }} · Accounts: {{ $server->cpanel_accounts_count }}
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <form method="POST" action="{{ route('admin.servers.health', $server) }}">
                                @csrf
                                <button type="submit" class="noc-btn-secondary text-xs">Health Probe</button>
                            </form>
                            <form method="POST" action="{{ route('admin.servers.sync', $server) }}">
                                @csrf
                                <button type="submit" class="noc-btn-secondary text-xs">Sync WHM</button>
                            </form>
                            <form method="POST" action="{{ route('admin.servers.dispatch', $server) }}">
                                @csrf
                                <button type="submit" class="noc-btn-primary text-xs">Run Backups</button>
                            </form>
                        </div>
                    </div>

                    <form method="POST" action="{{ route('admin.servers.update', $server) }}" class="pt-4 border-t border-slate-100 grid grid-cols-2 md:grid-cols-6 gap-3 items-end">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="name" value="{{ $server->name }}">
                        <input type="hidden" name="allowed_ip_cidr" value="{{ $server->allowed_ip_cidr }}">
                        <div>
                            <label class="block text-[11px] font-medium text-slate-500 mb-1">Status</label>
                            <select name="status" class="noc-input text-xs py-1.5">
                                @foreach(['active', 'maintenance', 'unreachable'] as $st)
                                    <option value="{{ $st }}" @selected($server->status === $st)>{{ ucfirst($st) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-[11px] font-medium text-slate-500 mb-1">Engine</label>
                            <select name="backup_engine" class="noc-input text-xs py-1.5">
                                <option value="restic" @selected($server->backup_engine === 'restic')>Restic</option>
                                <option value="borg" @selected($server->backup_engine === 'borg')>BorgBackup</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[11px] font-medium text-slate-500 mb-1">Max Load</label>
                            <input type="number" step="0.1" name="max_load_threshold" value="{{ $server->max_load_threshold }}" class="noc-input text-xs py-1.5">
                        </div>
                        <div>
                            <label class="block text-[11px] font-medium text-slate-500 mb-1">Concurrency</label>
                            <input type="number" name="max_concurrent_backups" value="{{ $server->max_concurrent_backups }}" class="noc-input text-xs py-1.5">
                        </div>
                        <div>
                            <label class="block text-[11px] font-medium text-slate-500 mb-1">Size Limit (MB)</label>
                            <input type="number" name="account_size_limit_mb" value="{{ $server->account_size_limit_mb }}" class="noc-input text-xs py-1.5">
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <label class="inline-flex items-center gap-1.5 text-xs text-slate-700">
                                <input type="checkbox" name="enforce_size_limit" value="1" @checked($server->enforce_size_limit) class="rounded bg-white border-slate-300 text-blue-600">
                                <span>Enforce Cap</span>
                            </label>
                            <button type="submit" class="noc-btn-secondary text-xs py-1.5 px-3">Save</button>
                        </div>
                    </form>
                </div>
            @endforeach
        </div>
    </div>
@endsection
