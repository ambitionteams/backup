@extends('layouts.admin')

@section('title', 'NOC Telemetry')
@section('header', 'Multi-Server Backup Telemetry')

@section('content')
    <!-- KPI Grid (White & Blue Theme) -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="noc-card p-5 border-t-4 border-t-blue-600">
            <div class="flex items-center justify-between text-xs font-medium text-slate-500">
                <span>WHM Cluster Nodes</span>
                <span class="p-2 rounded-lg bg-blue-50 text-blue-600"><i data-lucide="server" class="w-4 h-4"></i></span>
            </div>
            <div class="mt-2 flex items-baseline gap-2">
                <span class="text-2xl font-bold text-slate-900">{{ $stats['servers_active'] }}</span>
                <span class="text-xs text-slate-500">/ {{ $stats['servers_total'] }} total</span>
            </div>
            <div class="mt-2 text-[11px] font-mono font-medium text-emerald-600">Non-root runner · TLS verified</div>
        </div>

        <div class="noc-card p-5 border-t-4 border-t-indigo-500">
            <div class="flex items-center justify-between text-xs font-medium text-slate-500">
                <span>cPanel Accounts</span>
                <span class="p-2 rounded-lg bg-indigo-50 text-indigo-600"><i data-lucide="users" class="w-4 h-4"></i></span>
            </div>
            <div class="mt-2 flex items-baseline gap-2">
                <span class="text-2xl font-bold text-slate-900">{{ $stats['accounts_eligible'] }}</span>
                <span class="text-xs text-amber-600 font-mono font-semibold">({{ $stats['accounts_excluded_oversize'] }} excluded &gt;20GB)</span>
            </div>
            <div class="mt-2 text-[11px] text-slate-500">{{ $stats['accounts_total'] }} total discovered</div>
        </div>

        <div class="noc-card p-5 border-t-4 border-t-emerald-500">
            <div class="flex items-center justify-between text-xs font-medium text-slate-500">
                <span>24h Verified Snapshots</span>
                <span class="p-2 rounded-lg bg-emerald-50 text-emerald-600"><i data-lucide="shield-check" class="w-4 h-4"></i></span>
            </div>
            <div class="mt-2 flex items-baseline gap-2">
                <span class="text-2xl font-bold text-slate-900">{{ $stats['snapshots_24h_verified'] }}</span>
                @if($stats['snapshots_24h_failed'] > 0)
                    <span class="text-xs text-rose-600 font-mono font-semibold">{{ $stats['snapshots_24h_failed'] }} failed</span>
                @else
                    <span class="text-xs text-emerald-600 font-mono font-semibold">0 failed</span>
                @endif
            </div>
            <div class="mt-2 text-[11px] text-slate-500">
                Vaulted: {{ round($stats['total_backup_bytes'] / 1073741824, 2) }} GB logical
            </div>
        </div>

        <div class="noc-card p-5 border-t-4 border-t-sky-500">
            <div class="flex items-center justify-between text-xs font-medium text-slate-500">
                <span>Active Restores &amp; Vaults</span>
                <span class="p-2 rounded-lg bg-sky-50 text-sky-600"><i data-lucide="hard-drive" class="w-4 h-4"></i></span>
            </div>
            <div class="mt-2 flex items-baseline gap-2">
                <span class="text-2xl font-bold text-slate-900">{{ $stats['restores_pending'] }}</span>
                <span class="text-xs text-slate-500">active jobs</span>
            </div>
            <div class="mt-2 text-[11px] text-slate-500">{{ $stats['repositories_count'] }} AES-256 storage repositories</div>
        </div>
    </div>

    <!-- Server Health + Security Feed -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 noc-card overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between bg-gradient-to-r from-blue-50/60 to-white">
                <div>
                    <h2 class="text-sm font-bold text-slate-900">WHM Cluster Health &amp; Isolated Paths</h2>
                    <p class="text-xs text-slate-500">Existing backup server directories remain isolated via per-server prefixing.</p>
                </div>
                <a href="{{ route('admin.servers.index') }}" class="text-xs font-semibold text-blue-600 hover:text-blue-700">Manage Servers →</a>
            </div>
            <div class="divide-y divide-slate-100">
                @forelse($servers as $server)
                    <div class="p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4 hover:bg-blue-50/30 transition">
                        <div class="space-y-1">
                            <div class="flex items-center gap-2.5">
                                <span class="h-2.5 w-2.5 rounded-full {{ $server->status === 'active' ? 'bg-emerald-500' : ($server->status === 'maintenance' ? 'bg-amber-500' : 'bg-rose-500') }}"></span>
                                <span class="font-semibold text-sm text-slate-900">{{ $server->name }}</span>
                                <span class="px-2 py-0.5 rounded-md text-[11px] font-mono font-semibold bg-blue-50 text-blue-700 border border-blue-200 uppercase">{{ $server->backup_engine }}</span>
                            </div>
                            <div class="text-xs font-mono text-slate-500">
                                {{ $server->hostname }} · prefix: <span class="text-slate-800 font-medium">{{ $server->isolated_repo_prefix }}</span>
                            </div>
                            <div class="text-[11px] text-slate-500">
                                Accounts: {{ $server->cpanel_accounts_count }} · Size Cap: {{ $server->enforce_size_limit ? round($server->account_size_limit_mb / 1024, 1).' GB' : 'Unrestricted' }}
                            </div>
                        </div>

                        <div class="flex items-center gap-2.5">
                            <div class="text-right font-mono pr-1">
                                <div class="text-[11px] text-slate-500">1m Load</div>
                                <div class="text-sm font-bold {{ ($server->last_load_avg ?? 0) > $server->max_load_threshold ? 'text-rose-600' : 'text-emerald-600' }}">
                                    {{ number_format((float) ($server->last_load_avg ?? 0), 2) }} <span class="text-xs text-slate-400 font-normal">/ {{ $server->max_load_threshold }}</span>
                                </div>
                            </div>
                            <form method="POST" action="{{ route('admin.servers.sync', $server) }}">
                                @csrf
                                <button type="submit" class="noc-btn-secondary text-xs py-1.5 px-3">Sync</button>
                            </form>
                            <form method="POST" action="{{ route('admin.servers.dispatch', $server) }}">
                                @csrf
                                <button type="submit" class="noc-btn-primary text-xs py-1.5 px-3">Backup Now</button>
                            </form>
                        </div>
                    </div>
                @empty
                    <div class="p-8 text-center text-sm text-slate-500">No WHM servers registered yet.</div>
                @endforelse
            </div>
        </div>

        <!-- Security & Fail2ban Alerts -->
        <div class="noc-card overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between bg-gradient-to-r from-blue-50/60 to-white">
                <h2 class="text-sm font-bold text-slate-900">Security &amp; Policy Events</h2>
                <a href="{{ route('admin.audit.index') }}" class="text-xs font-semibold text-blue-600 hover:text-blue-700">Audit Log →</a>
            </div>
            <div class="divide-y divide-slate-100 max-h-96 overflow-y-auto">
                @forelse($securityAlerts as $alert)
                    <div class="p-3.5 space-y-1">
                        <div class="flex items-center justify-between gap-2">
                            <span class="px-2 py-0.5 rounded-md text-[10px] font-mono font-semibold uppercase {{ $alert->severity === 'critical' ? 'bg-rose-50 text-rose-700 border border-rose-200' : 'bg-amber-50 text-amber-700 border border-amber-200' }}">
                                {{ $alert->severity }}
                            </span>
                            <span class="text-[11px] font-mono text-slate-400">{{ $alert->created_at?->diffForHumans() }}</span>
                        </div>
                        <div class="text-xs font-mono font-semibold text-slate-800">{{ $alert->action }}</div>
                        <div class="text-[11px] text-slate-500 truncate">
                            Actor: {{ $alert->actor_id }} · IP: {{ $alert->ip_address ?? 'internal' }}
                        </div>
                    </div>
                @empty
                    <div class="p-6 text-center text-xs text-slate-500">No warning or critical security events recorded.</div>
                @endforelse
            </div>
        </div>
    </div>

    <!-- Recent Verified Snapshots -->
    <div class="noc-card overflow-hidden">
        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between bg-gradient-to-r from-blue-50/60 to-white">
            <h2 class="text-sm font-bold text-slate-900">Latest Immutable Snapshots (7-Day Rolling Window)</h2>
            <a href="{{ route('admin.snapshots.index') }}" class="text-xs font-semibold text-blue-600 hover:text-blue-700">View All →</a>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-50 text-slate-500 font-mono uppercase text-[11px] border-b border-slate-200">
                    <tr>
                        <th class="px-4 py-3">Snapshot ID</th>
                        <th class="px-4 py-3">cPanel Account</th>
                        <th class="px-4 py-3">Engine</th>
                        <th class="px-4 py-3">Size</th>
                        <th class="px-4 py-3">Delta (New / Chg)</th>
                        <th class="px-4 py-3">Integrity</th>
                        <th class="px-4 py-3">Captured</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($recentSnapshots as $snap)
                        <tr class="hover:bg-blue-50/30">
                            <td class="px-4 py-3 font-mono font-semibold text-blue-600">{{ $snap->short_id }}</td>
                            <td class="px-4 py-3">
                                <div class="font-semibold text-slate-900">{{ $snap->cpanelAccount?->username }}</div>
                                <div class="text-[11px] text-slate-500">{{ $snap->cpanelAccount?->domain }}</div>
                            </td>
                            <td class="px-4 py-3 font-mono uppercase text-slate-700">{{ $snap->engine }}</td>
                            <td class="px-4 py-3 font-mono font-medium text-slate-800">{{ $snap->formattedSize() }}</td>
                            <td class="px-4 py-3 font-mono text-slate-500">+{{ $snap->files_new }} / ~{{ $snap->files_changed }}</td>
                            <td class="px-4 py-3">
                                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold {{ $snap->status === 'verified' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200' }}">
                                    {{ ucfirst($snap->status) }}
                                </span>
                            </td>
                            <td class="px-4 py-3 font-mono text-slate-500">{{ $snap->snapshot_time?->diffForHumans() }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-4 py-6 text-center text-slate-500">No snapshots recorded yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
