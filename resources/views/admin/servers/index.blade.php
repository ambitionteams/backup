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

        <!-- Add WHM Server Form: only URL + root login -->
        <div x-show="showAdd || {{ $errors->any() ? 'true' : 'false' }}" x-cloak class="noc-card p-6 border-blue-200 bg-blue-50/20">
            <h3 class="text-sm font-bold text-slate-900 mb-1">Add WHM Server</h3>
            <p class="text-xs text-slate-500 mb-4">Enter the WHM address and root login. Everything else is set up automatically over SSH in the background.</p>
            <form method="POST" action="{{ route('admin.servers.store') }}" x-data="{ adv: false }" class="grid grid-cols-1 md:grid-cols-3 gap-4">
                @csrf
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">WHM URL or IP</label>
                    <input type="text" name="whm_url" value="{{ old('whm_url') }}" required class="noc-input" placeholder="https://whm03.example.com:2087">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Root Username</label>
                    <input type="text" name="root_username" value="{{ old('root_username', 'root') }}" required class="noc-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Root Password</label>
                    <input type="password" name="root_password" required autocomplete="new-password" class="noc-input">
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
                    <div class="font-semibold text-slate-800 mb-2">What happens automatically after you click Add</div>
                    <ol class="list-decimal ml-4 space-y-1">
                        <li>Logs in over SSH with the root password and reads the hostname, IP and number of CPU cores.</li>
                        <li>Creates a separate <code>backup-runner</code> user with its own SSH key, so backups never run as root.</li>
                        <li>Installs Restic if it is missing. Web and database services are not restarted.</li>
                        <li>Creates a WHM API token on the server, used to list cPanel accounts. You do not need to make one.</li>
                        <li>Connects the server to your backup server, then deletes the stored root password.</li>
                        <li>Finds all cPanel accounts.</li>
                    </ol>
                </div>

                <div class="md:col-span-3 flex justify-end gap-3">
                    <button type="button" @click="showAdd = false" class="noc-btn-secondary">Cancel</button>
                    <button type="submit" class="noc-btn-primary">Add &amp; Auto-Setup</button>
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
                                {{ $server->hostname }}:{{ $server->whm_port }} · SSH {{ $server->ssh_runner_user }}:{{ $server->ssh_port }} · <span title="This server's own folder on the backup server. Backups from different servers never mix, and existing folders on the backup server are never touched.">Backup folder ⓘ</span>: <span class="text-slate-800 font-semibold">{{ $server->isolated_repo_prefix }}</span>
                            </div>
                            <div class="text-[11px] text-slate-500">
                                Restic: {{ $server->restic_version ?? 'pending probe' }} · Borg: {{ $server->borg_version ?? 'pending probe' }} · Accounts: {{ $server->cpanel_accounts_count }}
                            </div>
                            @php
                                $ps = $server->provisioning_status ?? 'ready';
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
                            <div class="flex items-center gap-2 pt-1">
                                <span class="px-2 py-0.5 rounded-md text-[11px] font-semibold border {{ $psClass }}">{{ $psLabel }}</span>
                                @if($server->provisioning_log)
                                    <details class="text-[11px] text-slate-500">
                                        <summary class="cursor-pointer text-blue-600">Setup log</summary>
                                        <pre class="mt-1 p-2 bg-slate-50 border border-slate-200 rounded whitespace-pre-wrap font-mono">{{ $server->provisioning_log }}</pre>
                                    </details>
                                @endif
                            </div>
                            @if($server->status !== 'unreachable' && $server->last_health_error)
                                <div class="text-[11px] text-amber-800 bg-amber-50 border border-amber-200 rounded-md px-2 py-1 mt-1 break-words">
                                    Health check slow{{ $server->last_health_check_at ? ' ('.$server->last_health_check_at->diffForHumans().')' : '' }}: {{ \Illuminate\Support\Str::limit($server->last_health_error, 400) }} Backups are not affected.
                                </div>
                            @endif
                            @if($server->status === 'unreachable' && $server->last_health_error)
                                <div class="text-[11px] text-rose-700 bg-rose-50 border border-rose-200 rounded-md px-2 py-1 mt-1 break-words">
                                    Health check failed{{ $server->last_health_check_at ? ' ('.$server->last_health_check_at->diffForHumans().')' : '' }}: {{ \Illuminate\Support\Str::limit($server->last_health_error, 400) }}
                                </div>
                            @endif
                            @if($ps === 'failed')
                                <form method="POST" action="{{ route('admin.servers.reprovision', $server) }}" class="flex flex-wrap items-center gap-2 pt-1">
                                    @csrf
                                    <input type="password" name="root_password" placeholder="Root password (if it was wrong)" autocomplete="new-password" class="noc-input text-xs py-1.5 w-64">
                                    <button type="submit" class="noc-btn-primary text-xs">Retry Setup</button>
                                </form>
                            @endif
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <form method="POST" action="{{ route('admin.servers.test', $server) }}">
                                @csrf
                                <button type="submit" class="noc-btn-secondary text-xs">Test Connection</button>
                            </form>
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
                            <form method="POST" action="{{ route('admin.servers.destroy', $server) }}" onsubmit="return confirm({{ \Illuminate\Support\Js::from("Delete {$server->hostname} from the panel? All its backups stop now. Backup files already on the destination are not deleted.") }});">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="noc-btn-secondary text-xs text-rose-700"><i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Delete</button>
                            </form>
                        </div>
                    </div>

                    {{-- Backup Job: choose destination + size rule, then Start (JetBackup-style) --}}
                    @php
                        $mode = $server->size_filter_mode ?? 'max';
                        $limitGb = max(1, (int) round(($server->account_size_limit_mb ?: 20480) / 1024));
                        $dest = $server->storageRepository;
                    @endphp
                    <div class="pt-4 border-t border-slate-100">
                        <div class="flex flex-wrap items-center gap-2 mb-3">
                            <span class="text-sm font-bold text-slate-900">Backup Job</span>
                            @if($server->backups_enabled && $dest)
                                <span class="px-2 py-0.5 rounded-md text-[11px] font-semibold border bg-emerald-50 text-emerald-700 border-emerald-200">Running · daily {{ config('backupserver.backup_time', '02:00') }} {{ config('backupserver.schedule_timezone') === 'Asia/Kolkata' ? 'IST' : config('backupserver.schedule_timezone') }} → {{ $dest->name }}</span>
                            @else
                                <span class="px-2 py-0.5 rounded-md text-[11px] font-semibold border bg-slate-50 text-slate-600 border-slate-200">Not started</span>
                            @endif
                        </div>
                        @if($server->backups_ok_count + $server->backups_failed_count + $server->backups_running_count + $server->backups_pending_count > 0)
                            <div class="flex flex-wrap items-center gap-2 mb-3 text-[11px] font-semibold">
                                <span class="text-slate-500 font-normal">Backups:</span>
                                <a href="{{ route('admin.accounts.index', ['filter' => 'eligible', 'q' => '']) }}" class="px-2 py-0.5 rounded-md border bg-emerald-50 text-emerald-700 border-emerald-200">{{ $server->backups_ok_count }} OK</a>
                                <a href="{{ route('admin.accounts.index', ['filter' => 'in_progress']) }}" class="px-2 py-0.5 rounded-md border bg-blue-50 text-blue-700 border-blue-200">{{ $server->backups_running_count }} running</a>
                                <a href="{{ route('admin.accounts.index', ['filter' => 'in_progress']) }}" class="px-2 py-0.5 rounded-md border bg-slate-50 text-slate-600 border-slate-200">{{ $server->backups_pending_count }} queued</a>
                                <a href="{{ route('admin.accounts.index', ['filter' => 'failed']) }}" class="px-2 py-0.5 rounded-md border {{ $server->backups_failed_count ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-slate-50 text-slate-500 border-slate-200' }}">{{ $server->backups_failed_count }} failed</a>
                                <span class="text-slate-400 font-normal">· click a number to see the accounts and the reason</span>
                            </div>
                        @endif

                        @if($destinations->isEmpty())
                            <p class="text-xs text-slate-500">
                                First add a destination on the <a href="{{ route('admin.repositories.index') }}" class="text-blue-600 font-semibold">Destinations</a> page.
                            </p>
                        @else
                            <form method="POST" action="{{ route('admin.servers.backup-job', $server) }}" class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                                @csrf
                                <div class="md:col-span-4">
                                    <label class="block text-[11px] font-medium text-slate-500 mb-1">Destination</label>
                                    <select name="storage_repository_id" class="noc-input text-xs py-1.5">
                                        @foreach($destinations as $d)
                                            <option value="{{ $d->id }}" @selected(($dest?->id ?? $destinations->first()->id) === $d->id) @disabled($d->provisioning_status !== 'ready')>
                                                {{ $d->name }}{{ $d->provisioning_status !== 'ready' ? ' (not ready)' : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="md:col-span-4">
                                    <label class="block text-[11px] font-medium text-slate-500 mb-1">Which cPanel accounts</label>
                                    <select name="size_filter_mode" class="noc-input text-xs py-1.5">
                                        <option value="min" @selected($mode === 'min')>Only accounts larger than the size</option>
                                        <option value="max" @selected($mode === 'max')>Only accounts up to the size</option>
                                        <option value="all" @selected($mode === 'all')>All accounts</option>
                                    </select>
                                </div>
                                <div class="md:col-span-2">
                                    <label class="block text-[11px] font-medium text-slate-500 mb-1">Size (GB)</label>
                                    <input type="number" name="account_size_limit_gb" value="{{ $limitGb }}" min="1" class="noc-input text-xs py-1.5">
                                </div>
                                <div class="md:col-span-2 flex gap-2">
                                    <button type="submit" name="action" value="start" class="noc-btn-primary text-xs py-1.5 px-3 flex-1" @disabled($server->provisioning_status !== 'ready')>
                                        {{ $server->backups_enabled ? 'Save' : 'Start Backups' }}
                                    </button>
                                    @if($server->backups_enabled)
                                        <button type="submit" name="action" value="stop" class="noc-btn-secondary text-xs py-1.5 px-3">Stop</button>
                                    @endif
                                </div>
                            </form>
                            <p class="mt-2 text-[11px] text-slate-500">
                                Every matching account, including accounts created later, is backed up daily at {{ config('backupserver.backup_time', '02:00') }} {{ config('backupserver.schedule_timezone') === 'Asia/Kolkata' ? 'IST' : config('backupserver.schedule_timezone') }} (incremental, encrypted).
                                Each backup is kept {{ $dest?->keepWithinDays() ?? 7 }} days and then deleted automatically.
                                Clients restore from cPanel → Files → <strong>Backup &amp; Restore</strong>{{ $server->cpanel_plugin_installed ? '' : ' (icon not installed yet: re-run setup)' }}.
                            </p>
                        @endif
                    </div>

                    <details class="pt-3 border-t border-slate-100">
                    <summary class="cursor-pointer text-xs font-semibold text-slate-500">Advanced settings</summary>
                    <form method="POST" action="{{ route('admin.servers.update', $server) }}" class="pt-3 grid grid-cols-2 md:grid-cols-6 gap-3 items-end">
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
                            <label class="block text-[11px] font-medium text-slate-500 mb-1" title="The program that makes the backups. Restic is the default and is installed automatically. Change this only if Borg is installed on both servers.">Engine ⓘ</label>
                            <select name="backup_engine" class="noc-input text-xs py-1.5">
                                <option value="restic" @selected($server->backup_engine === 'restic')>Restic</option>
                                <option value="borg" @selected($server->backup_engine === 'borg')>BorgBackup</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[11px] font-medium text-slate-500 mb-1" title="If the server's 1-minute load average is above this number, the backup waits so live websites do not slow down. Set automatically to 80% of the CPU cores.">Max Load ⓘ</label>
                            <input type="number" step="0.1" name="max_load_threshold" value="{{ $server->max_load_threshold }}" class="noc-input text-xs py-1.5">
                        </div>
                        <div>
                            <label class="block text-[11px] font-medium text-slate-500 mb-1" title="How many cPanel accounts are backed up at the same time on this server.">Concurrency ⓘ</label>
                            <input type="number" name="max_concurrent_backups" value="{{ $server->max_concurrent_backups }}" class="noc-input text-xs py-1.5">
                        </div>
                        {{-- Size rule is edited in the Backup Job panel above --}}
                        <input type="hidden" name="account_size_limit_mb" value="{{ $server->account_size_limit_mb }}">
                        <input type="hidden" name="enforce_size_limit" value="{{ $server->enforce_size_limit ? 1 : 0 }}">
                        <div class="flex items-end justify-end">
                            <button type="submit" class="noc-btn-secondary text-xs py-1.5 px-3">Save</button>
                        </div>
                    </form>
                    @if($server->provisioning_status === 'ready')
                        <form method="POST" action="{{ route('admin.servers.reprovision', $server) }}" class="pt-3 flex flex-wrap items-center gap-2">
                            @csrf
                            <span class="text-[11px] text-slate-500">Re-run setup (reinstalls cPanel icon, keys and tools):</span>
                            <input type="password" name="root_password" required placeholder="Root password" autocomplete="new-password" class="noc-input text-xs py-1.5 w-48">
                            <button type="submit" class="noc-btn-secondary text-xs py-1.5 px-3">Re-run Setup</button>
                        </form>
                    @endif
                    </details>
                </div>
            @endforeach
        </div>
    </div>
@endsection
