@extends('layouts.admin')

@section('title', 'NOC Telemetry')
@section('header', 'Multi-Server Backup Telemetry')

@section('content')
    <!-- KPI Grid -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="noc-card p-5">
            <div class="flex items-center justify-between text-xs text-slate-400">
                <span>WHM Cluster Nodes</span>
                <i data-lucide="server" class="w-4 h-4 text-cyan-400"></i>
            </div>
            <div class="mt-2 flex items-baseline gap-2">
                <span class="text-2xl font-bold text-white">{{ $stats['servers_active'] }}</span>
                <span class="text-xs text-slate-500">/ {{ $stats['servers_total'] }} total</span>
            </div>
            <div class="mt-2 text-[11px] font-mono text-emerald-400">Non-root runner · TLS verified</div>
        </div>

        <div class="noc-card p-5">
            <div class="flex items-center justify-between text-xs text-slate-400">
                <span>cPanel Accounts</span>
                <i data-lucide="users" class="w-4 h-4 text-indigo-400"></i>
            </div>
            <div class="mt-2 flex items-baseline gap-2">
                <span class="text-2xl font-bold text-white">{{ $stats['accounts_eligible'] }}</span>
                <span class="text-xs text-amber-400 font-mono">({{ $stats['accounts_excluded_oversize'] }} excluded &gt;20GB)</span>
            </div>
            <div class="mt-2 text-[11px] text-slate-400">{{ $stats['accounts_total'] }} total discovered</div>
        </div>

        <div class="noc-card p-5">
            <div class="flex items-center justify-between text-xs text-slate-400">
                <span>24h Verified Snapshots</span>
                <i data-lucide="shield-check" class="w-4 h-4 text-emerald-400"></i>
            </div>
            <div class="mt-2 flex items-baseline gap-2">
                <span class="text-2xl font-bold text-white">{{ $stats['snapshots_24h_verified'] }}</span>
                @if($stats['snapshots_24h_failed'] > 0)
                    <span class="text-xs text-rose-400 font-mono">{{ $stats['snapshots_24h_failed'] }} failed</span>
                @else
                    <span class="text-xs text-emerald-400 font-mono">0 failed</span>
                @endif
            </div>
            <div class="mt-2 text-[11px] text-slate-400">
                Vaulted: {{ round($stats['total_backup_bytes'] / 1073741824, 2) }} GB logical
            </div>
        </div>

        <div class="noc-card p-5">
            <div class="flex items-center justify-between text-xs text-slate-400">
                <span>Active Restores &amp; Vaults</span>
                <i data-lucide="hard-drive" class="w-4 h-4 text-amber-400"></i>
            </div>
            <div class="mt-2 flex items-baseline gap-2">
                <span class="text-2xl font-bold text-white">{{ $stats['restores_pending'] }}</span>
                <span class="text-xs text-slate-500">active jobs</span>
            </div>
            <div class="mt-2 text-[11px] text-slate-400">{{ $stats['repositories_count'] }} AES-256 storage repositories</div>
        </div>
    </div>

    <!-- Server Health + Security Feed -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 noc-card overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-800/80 flex items-center justify-between">
                <div>
                    <h2 class="text-sm font-semibold text-white">WHM Cluster Health &amp; Isolated Paths</h2>
                    <p class="text-xs text-slate-400">Existing backup server directories remain isolated via per-server prefixing.</p>
                </div>
                <a href="{{ route('admin.servers.index') }}" class="text-xs font-medium text-cyan-400 hover:text-cyan-300">Manage Servers →</a>
            </div>
            <div class="divide-y divide-slate-800/60">
                @forelse($servers as $server)
                    <div class="p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4 hover:bg-slate-900/40 transition">
                        <div class="space-y-1">
                            <div class="flex items-center gap-2.5">
                                <span class="h-2.5 w-2.5 rounded-full {{ $server->status === 'active' ? 'bg-emerald-400' : ($server->status === 'maintenance' ? 'bg-amber-400' : 'bg-rose-500') }}"></span>
                                <span class="font-semibold text-sm text-white">{{ $server->name }}</span>
                                <span class="px-2 py-0.5 rounded text-[11px] font-mono bg-slate-800 text-cyan-300 uppercase">{{ $server->backup_engine }}</span>
                            </div>
                            <div class="text-xs font-mono text-slate-400">
                                {{ $server->hostname }} · prefix: <span class="text-slate-200">{{ $server->isolated_repo_prefix }}</span>
                            </div>
                            <div class="text-[11px] text-slate-500">
                                Accounts: {{ $server->cpanel_accounts_count }} · Size Cap: {{ $server->enforce_size_limit ? round($server->account_size_limit_mb / 1024, 1).' GB' : 'Unrestricted' }}
                            </div>
                        </div>

                        <div class="flex items-center gap-3">
                            <div class="text-right font-mono">
                                <div class="text-xs text-slate-400">1m Load</div>
                                <div class="text-sm font-semibold {{ ($server->last_load_avg ?? 0) > $server->max_load_threshold ? 'text-rose-400' : 'text-emerald-400' }}">
                                    {{ number_format((float) ($server->last_load_avg ?? 0), 2) }} <span class="text-xs text-slate-500">/ {{ $server->max_load_threshold }}</span>
                                </div>
                            </div>
                            <form method="POST" action="{{ route('admin.servers.sync', $server) }}">
                                @csrf
                                <button type="submit" class="noc-btn-secondary text-xs py-1.5 px-2.5">Sync</button>
                            </form>
                            <form method="POST" action="{{ route('admin.servers.dispatch', $server) }}">
                                @csrf
                                <button type="submit" class="noc-btn-primary text-xs py-1.5 px-2.5">Backup Now</button>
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
            <div class="px-5 py-4 border-b border-slate-800/80 flex items-center justify-between">
                <h2 class="text-sm font-semibold text-white">Security &amp; Policy Events</h2>
                <a href="{{ route('admin.audit.index') }}" class="text-xs text-cyan-400 hover:text-cyan-300">Audit Log →</a>
            </div>
            <div class="divide-y divide-slate-800/60 max-h-96 overflow-y-auto">
                @forelse($securityAlerts as $alert)
                    <div class="p-3.5 space-y-1">
                        <div class="flex items-center justify-between gap-2">
                            <span class="px-2 py-0.5 rounded text-[10px] font-mono uppercase {{ $alert->severity === 'critical' ? 'bg-rose-500/20 text-rose-300 border border-rose-500/30' : 'bg-amber-500/20 text-amber-300 border border-amber-500/30' }}">
                                {{ $alert->severity }}
                            </span>
                            <span class="text-[11px] font-mono text-slate-500">{{ $alert->created_at?->diffForHumans() }}</span>
                        </div>
                        <div class="text-xs font-mono text-slate-200">{{ $alert->action }}</div>
                        <div class="text-[11px] text-slate-400 truncate">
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
        <div class="px-5 py-4 border-b border-slate-800/80 flex items-center justify-between">
            <h2 class="text-sm font-semibold text-white">Latest Immutable Snapshots (7-Day Rolling Window)</h2>
            <a href="{{ route('admin.snapshots.index') }}" class="text-xs text-cyan-400 hover:text-cyan-300">View All →</a>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/70 text-slate-400 font-mono uppercase text-[11px]">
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
                <tbody class="divide-y divide-slate-800/60">
                    @forelse($recentSnapshots as $snap)
                        <tr class="hover:bg-slate-900/40">
                            <td class="px-4 py-3 font-mono text-cyan-300">{{ $snap->short_id }}</td>
                            <td class="px-4 py-3">
                                <div class="font-medium text-white">{{ $snap->cpanelAccount?->username }}</div>
                                <div class="text-[11px] text-slate-400">{{ $snap->cpanelAccount?->domain }}</div>
                            </td>
                            <td class="px-4 py-3 font-mono uppercase text-slate-300">{{ $snap->engine }}</td>
                            <td class="px-4 py-3 font-mono text-slate-200">{{ $snap->formattedSize() }}</td>
                            <td class="px-4 py-3 font-mono text-slate-400">+{{ $snap->files_new }} / ~{{ $snap->files_changed }}</td>
                            <td class="px-4 py-3">
                                <span class="px-2 py-0.5 rounded-full text-[11px] font-medium {{ $snap->status === 'verified' ? 'bg-emerald-500/15 text-emerald-300 border border-emerald-500/30' : 'bg-rose-500/15 text-rose-300 border border-rose-500/30' }}">
                                    {{ ucfirst($snap->status) }}
                                </span>
                            </td>
                            <td class="px-4 py-3 font-mono text-slate-400">{{ $snap->snapshot_time?->diffForHumans() }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-4 py-6 text-center text-slate-500">No snapshots recorded yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
