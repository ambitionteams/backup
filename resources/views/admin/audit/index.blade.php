@extends('layouts.admin')

@section('title', 'Security & Audit')
@section('header', 'Immutable Audit Log & Fail2ban Security Telemetry')

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-1.5">
            @foreach(['all' => 'All Events', 'info' => 'Info', 'warning' => 'Warnings', 'critical' => 'Critical'] as $key => $label)
                <a href="{{ route('admin.audit.index', ['severity' => $key]) }}"
                   class="px-3 py-1.5 rounded-lg text-xs font-medium {{ $severity === $key ? 'bg-cyan-500 text-slate-950 font-semibold' : 'bg-slate-900 text-slate-300 border border-slate-800' }}">
                    {{ $label }}
                </a>
            @endforeach
        </div>
        <div class="text-xs font-mono text-slate-400">
            Fail2ban Jail: <span class="text-emerald-400">laravel-backup-guard</span> (5 failures / 10m → 24h ban)
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 noc-card overflow-hidden">
            <div class="px-5 py-3.5 border-b border-slate-800/80">
                <h3 class="text-sm font-semibold text-white">Append-Only Database Audit Trail</h3>
            </div>
            <div class="divide-y divide-slate-800/60">
                @foreach($logs as $log)
                    <div class="p-4 flex items-start justify-between gap-4">
                        <div class="space-y-1 min-w-0">
                            <div class="flex items-center gap-2">
                                <span class="px-2 py-0.5 rounded text-[10px] font-mono uppercase {{ $log->severity === 'critical' ? 'bg-rose-500/20 text-rose-300' : ($log->severity === 'warning' ? 'bg-amber-500/20 text-amber-300' : 'bg-slate-800 text-slate-300') }}">
                                    {{ $log->severity }}
                                </span>
                                <span class="font-mono text-xs text-cyan-300">{{ $log->action }}</span>
                            </div>
                            <div class="text-xs text-slate-400 font-mono truncate">
                                {{ $log->actor_type }}:{{ $log->actor_id }} · IP {{ $log->ip_address ?? 'system' }}
                            </div>
                            @if(! empty($log->metadata))
                                <pre class="text-[11px] font-mono text-slate-400 bg-slate-950/80 rounded p-2 overflow-x-auto">{{ json_encode($log->metadata, JSON_UNESCAPED_SLASHES) }}</pre>
                            @endif
                        </div>
                        <span class="text-[11px] font-mono text-slate-500 shrink-0">{{ $log->created_at?->format('Y-m-d H:i:s') }}</span>
                    </div>
                @endforeach
            </div>
            <div class="px-4 py-3 border-t border-slate-800/80">{{ $logs->links() }}</div>
        </div>

        <div class="noc-card overflow-hidden">
            <div class="px-5 py-3.5 border-b border-slate-800/80">
                <h3 class="text-sm font-semibold text-white">storage/logs/security.log (Fail2ban Feed)</h3>
            </div>
            <div class="p-4 space-y-2 max-h-[600px] overflow-y-auto font-mono text-[11px]">
                @forelse($securityTail as $line)
                    <div class="p-2 rounded bg-slate-950 border border-slate-800 text-slate-300 break-all">{{ $line }}</div>
                @empty
                    <div class="text-slate-500 text-xs">No Fail2ban security alerts logged yet.</div>
                @endforelse
            </div>
        </div>
    </div>
@endsection
