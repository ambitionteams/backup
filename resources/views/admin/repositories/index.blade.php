@extends('layouts.admin')

@section('title', 'Destinations')
@section('header', 'Backup Destinations')

@section('content')
    <div x-data="{ showAdd: {{ $errors->any() ? 'true' : 'false' }} }" class="space-y-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <p class="text-xs text-slate-500">
                Where backups are stored, like a JetBackup destination: a backup server, a login (root, or a cPanel account on that server) and a folder path. The SSH key and encryption password are created automatically.
            </p>
            <button @click="showAdd = !showAdd" class="noc-btn-primary shrink-0">
                <i data-lucide="plus" class="w-4 h-4"></i>
                Add Destination
            </button>
        </div>

        <div x-show="showAdd" x-cloak class="noc-card p-6 border-blue-200 bg-blue-50/20">
            <form method="POST" action="{{ route('admin.repositories.store') }}" x-data="{ adv: false }" class="grid grid-cols-1 md:grid-cols-3 gap-4">
                @csrf
                <div class="md:col-span-3">
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Destination Name <span class="font-normal text-slate-400">(optional)</span></label>
                    <input type="text" name="name" value="{{ old('name') }}" class="noc-input" placeholder="Backup Server 1">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Backup Server IP or Hostname</label>
                    <input type="text" name="ssh_host" value="{{ old('ssh_host') }}" required class="noc-input" placeholder="10.20.30.50">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Username <span class="font-normal text-slate-400">(root or a cPanel account)</span></label>
                    <input type="text" name="root_username" value="{{ old('root_username', 'root') }}" required class="noc-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Password</label>
                    <input type="password" name="root_password" required autocomplete="new-password" class="noc-input">
                </div>
                <div class="md:col-span-3">
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Backup Path on that server</label>
                    <input type="text" name="path" value="{{ old('path', '/backup/backupguard') }}" required class="noc-input font-mono" placeholder="/backup/backupguard">
                    <p class="mt-1 text-[11px] text-slate-500">Folder is created if missing. Backups go into a <code>backupguard</code> sub-folder inside it; anything already in this path is left untouched.<br>With a cPanel account login, use a folder inside that account, for example <code>/home/USERNAME/backups</code> (not inside <code>public_html</code> or <code>mail</code>). The account needs SSH access enabled in WHM.</p>
                </div>

                <div class="md:col-span-3">
                    <button type="button" @click="adv = !adv" class="text-xs text-blue-600 font-semibold">
                        <span x-text="adv ? '− Hide' : '+ SSH port is not 22?'"></span>
                    </button>
                    <div x-show="adv" x-cloak class="mt-2 max-w-xs">
                        <label class="block text-xs font-semibold text-slate-700 mb-1">SSH Port</label>
                        <input type="number" name="ssh_port" value="{{ old('ssh_port', 22) }}" class="noc-input">
                    </div>
                </div>

                <div class="md:col-span-3 rounded-lg bg-white border border-slate-200 p-4 text-xs text-slate-600">
                    <div class="font-semibold text-slate-800 mb-2">What happens automatically</div>
                    <ol class="list-decimal ml-4 space-y-1">
                        <li>Creates the path and a <code>backupguard</code> sub-folder in it. Other folders on the server are not touched.</li>
                        <li>With root: creates a <code>backup-runner</code> user that can write only to that folder. With a cPanel account: uses that account, and nothing outside it is changed. Either way a new SSH key is added that works for file transfer (SFTP) only.</li>
                        <li>Generates a random encryption password for the backups and stores it encrypted.</li>
                        <li>Connects every WHM server that is already set up, then deletes the stored password.</li>
                        <li>Keeps a rolling 7 days of backups.</li>
                    </ol>
                </div>

                <div class="md:col-span-3 flex justify-end gap-2">
                    <button type="button" @click="showAdd = false" class="noc-btn-secondary">Cancel</button>
                    <button type="submit" class="noc-btn-primary">Add &amp; Auto-Setup</button>
                </div>
            </form>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            @foreach($repositories as $repo)
                @php
                    $ps = $repo->provisioning_status ?? 'ready';
                    $psClass = [
                        'ready' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                        'failed' => 'bg-rose-50 text-rose-700 border-rose-200',
                    ][$ps] ?? 'bg-amber-50 text-amber-700 border-amber-200';
                    $psLabel = [
                        'ready' => 'Setup complete',
                        'failed' => 'Setup failed',
                        'provisioning' => 'Setting up…',
                        'pending' => 'Waiting in queue…',
                    ][$ps] ?? $ps;
                @endphp
                <div class="noc-card p-5 space-y-3">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-2.5">
                            <span class="px-2.5 py-0.5 rounded-md text-[11px] font-mono font-semibold uppercase bg-blue-50 text-blue-700 border border-blue-200">{{ $repo->driver }}</span>
                            <h3 class="text-sm font-bold text-slate-900">{{ $repo->name }}</h3>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="px-2 py-0.5 rounded-md text-[10px] font-semibold border {{ $psClass }}">{{ $psLabel }}</span>
                            @if($repo->is_default)
                                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-mono font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">DEFAULT</span>
                            @endif
                        </div>
                    </div>
                    <div class="text-xs font-mono text-slate-500 space-y-1">
                        @if($repo->ssh_host)
                            <div>Server: <span class="text-slate-900 font-medium">{{ $repo->ssh_host }}:{{ $repo->ssh_port }}</span></div>
                        @endif
                        <div>Folder: <span class="text-blue-600 font-semibold">{{ rtrim($repo->bucket, '/') }}/{{ $repo->base_path }}</span></div>
                        @if($repo->endpoint)
                            <div>Endpoint: <span class="text-slate-700">{{ $repo->endpoint }}</span></div>
                        @endif
                    </div>
                    @if($repo->provisioning_log)
                        <details class="text-[11px] text-slate-500">
                            <summary class="cursor-pointer text-blue-600">Setup log</summary>
                            <pre class="mt-1 p-2 bg-slate-50 border border-slate-200 rounded whitespace-pre-wrap font-mono">{{ $repo->provisioning_log }}</pre>
                        </details>
                    @endif
                    @if($ps === 'failed')
                        <form method="POST" action="{{ route('admin.repositories.reprovision', $repo) }}" class="flex flex-wrap items-center gap-2">
                            @csrf
                            <input type="text" name="root_username" value="{{ $repo->ssh_username && $repo->ssh_username !== 'backup-runner' ? $repo->ssh_username : 'root' }}" class="noc-input text-xs py-1.5 w-28">
                            <input type="password" name="root_password" required placeholder="Password" autocomplete="new-password" class="noc-input text-xs py-1.5 w-48">
                            <button type="submit" class="noc-btn-primary text-xs">Retry Setup</button>
                        </form>
                    @endif
                    <div class="flex flex-wrap items-center gap-2">
                        @if($repo->ssh_host)
                            <form method="POST" action="{{ route('admin.repositories.test', $repo) }}">
                                @csrf
                                <button type="submit" class="noc-btn-secondary text-xs">Test Connection</button>
                            </form>
                        @endif
                        <form method="POST" action="{{ route('admin.repositories.destroy', $repo) }}" onsubmit="return confirm({{ \Illuminate\Support\Js::from("Delete destination {$repo->name}? Every backup that uses it stops now. Backup files already on it are not deleted.") }});">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="noc-btn-secondary text-xs text-rose-700"><i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Delete</button>
                        </form>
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
