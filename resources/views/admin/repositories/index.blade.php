@extends('layouts.admin')

@section('title', 'Storage Vaults')
@section('header', 'AES-256 Storage Repositories & 7-Day Retention')

@section('content')
    <div x-data="{ showAdd: false }" class="space-y-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <p class="text-xs text-slate-500">
                Supports S3, Backblaze B2, Wasabi, MinIO, or an Isolated SSH/Local Backup Server path. Credentials are AES-256 encrypted and injected only via ephemeral process <code class="text-blue-600 font-semibold">$env</code>.
            </p>
            <button @click="showAdd = !showAdd" class="noc-btn-primary shrink-0">
                <i data-lucide="plus" class="w-4 h-4"></i>
                Add Storage Vault
            </button>
        </div>

        <div x-show="showAdd" x-cloak class="noc-card p-6 border-blue-200 bg-blue-50/20">
            <form method="POST" action="{{ route('admin.repositories.store') }}" class="grid grid-cols-1 md:grid-cols-3 gap-4">
                @csrf
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Vault Name</label>
                    <input type="text" name="name" required class="noc-input" placeholder="Backup Server Vault">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Driver</label>
                    <select name="driver" class="noc-input">
                        <option value="s3">AWS S3</option>
                        <option value="wasabi">Wasabi S3</option>
                        <option value="b2">Backblaze B2</option>
                        <option value="minio">MinIO S3</option>
                        <option value="local_ssh">Dedicated Backup Server (SSH Path)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Bucket / Root Path</label>
                    <input type="text" name="bucket" required class="noc-input" placeholder="my-bucket or /backup-vault">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">S3 Endpoint (optional for local_ssh)</label>
                    <input type="text" name="endpoint" class="noc-input" placeholder="s3.wasabisys.com">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Region</label>
                    <input type="text" name="region" value="us-east-1" required class="noc-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Isolated Base Folder (Never touches existing backups)</label>
                    <input type="text" name="base_path" value="cpanel-backup-dashboard" required class="noc-input">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">SSH Host (if local_ssh)</label>
                    <input type="text" name="ssh_host" class="noc-input" placeholder="10.20.30.50">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">SSH Port</label>
                    <input type="number" name="ssh_port" value="22" class="noc-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">SSH Runner User</label>
                    <input type="text" name="ssh_username" value="backup-runner" class="noc-input">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Access Key ID (S3)</label>
                    <input type="password" name="access_key" class="noc-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Secret Access Key (S3)</label>
                    <input type="password" name="secret_key" class="noc-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Master Restic/Borg Passphrase (min 12 chars)</label>
                    <input type="password" name="restic_password" required class="noc-input">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Rolling Retention Window (Days)</label>
                    <input type="number" name="keep_within_days" value="7" min="7" required class="noc-input">
                </div>
                <div class="flex items-end pb-2">
                    <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                        <input type="checkbox" name="is_default" value="1" class="rounded bg-white border-slate-300 text-blue-600">
                        <span>Set as Default Vault</span>
                    </label>
                </div>
                <div class="flex items-end justify-end gap-2">
                    <button type="button" @click="showAdd = false" class="noc-btn-secondary">Cancel</button>
                    <button type="submit" class="noc-btn-primary">Create Vault</button>
                </div>
            </form>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            @foreach($repositories as $repo)
                <div class="noc-card p-5 space-y-3">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-2.5">
                            <span class="px-2.5 py-0.5 rounded-md text-[11px] font-mono font-semibold uppercase bg-blue-50 text-blue-700 border border-blue-200">{{ $repo->driver }}</span>
                            <h3 class="text-sm font-bold text-slate-900">{{ $repo->name }}</h3>
                        </div>
                        @if($repo->is_default)
                            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-mono font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">DEFAULT</span>
                        @endif
                    </div>
                    <div class="text-xs font-mono text-slate-500 space-y-1">
                        <div>Bucket/Root: <span class="text-slate-900 font-medium">{{ $repo->bucket }}</span></div>
                        <div>Isolated Base Path: <span class="text-blue-600 font-semibold">{{ $repo->base_path }}</span></div>
                        @if($repo->endpoint)
                            <div>Endpoint: <span class="text-slate-700">{{ $repo->endpoint }}</span></div>
                        @endif
                    </div>
                    <div class="pt-3 border-t border-slate-100 flex items-center justify-between text-xs text-slate-500">
                        <span>Retention: <strong class="text-slate-900">{{ $repo->keepWithinDays() }}-day rolling</strong></span>
                        <span>{{ $repo->accounts_count }} accounts · {{ $repo->snapshots_count }} snapshots</span>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
@endsection
