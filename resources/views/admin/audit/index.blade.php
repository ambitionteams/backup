@extends('layouts.admin')

@section('title', 'Security & Audit')
@section('header', 'Immutable Audit Log & Fail2ban Security Telemetry')

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-1.5">
            @foreach(['all' => 'All Events', 'info' => 'Info', 'warning' => 'Warnings', 'critical' => 'Critical'] as $key => $label)
                <a href="{{ route('admin.audit.index', ['severity' => $key]) }}"
                   class="px-3.5 py-1.5 rounded-xl text-xs font-semibold transition {{ $severity === $key ? 'bg-blue-600 text-white shadow-sm' : 'bg-white text-slate-600 hover:bg-blue-50 border border-slate-200' }}">
                    {{ $label }}
                </a>
            @endforeach
        </div>
        <div class="text-xs font-mono text-slate-600 bg-white px-3 py-1.5 rounded-xl border border-slate-200">
            Fail2ban Jail: <span class="text-emerald-600 font-semibold">laravel-backup-guard</span> (5 failures / 10m → 24h ban)
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 noc-card overflow-hidden">
            <div class="px-5 py-3.5 border-b border-slate-100 bg-gradient-to-r from-blue-50/60 to-white">
                <h3 class="text-sm font-bold text-slate-900">Append-Only Database Audit Trail</h3>
            </div>
            <div class="divide-y divide-slate-100">
                @foreach($logs as $log)
                    <div class="p-4 flex items-start justify-between gap-4">
                        <div class="space-y-1 min-w-0">
                            <div class="flex items-center gap-2">
                                <span class="px-2 py-0.5 rounded-md text-[10px] font-mono font-semibold uppercase {{ $log->severity === 'critical' ? 'bg-rose-50 text-rose-700 border border-rose-200' : ($log->severity === 'warning' ? 'bg-amber-50 text-amber-700 border border-amber-200' : 'bg-blue-50 text-blue-700 border border-blue-200') }}">
                                    {{ $log->severity }}
                                </span>
                                <span class="font-mono text-xs font-semibold text-blue-700">{{ $log->action }}</span>
                            </div>
                            <div class="text-xs text-slate-500 font-mono truncate">
                                {{ $log->actor_type }}:{{ $log->actor_id }} · IP {{ $log->ip_address ?? 'system' }}
                            </div>
                            @if(! empty($log->metadata))
                                <pre class="text-[11px] font-mono text-slate-700 bg-slate-50 border border-slate-200 rounded-lg p-2 overflow-x-auto">{{ json_encode($log->metadata, JSON_UNESCAPED_SLASHES) }}</pre>
                            @endif
                        </div>
                        <span class="text-[11px] font-mono text-slate-400 shrink-0">{{ $log->created_at?->format('Y-m-d H:i:s') }}</span>
                    </div>
                @endforeach
            </div>
            <div class="px-4 py-3 border-t border-slate-100">{{ $logs->links() }}</div>
        </div>

        <div class="noc-card overflow-hidden">
            <div class="px-5 py-3.5 border-b border-slate-100 bg-gradient-to-r from-blue-50/60 to-white">
                <h3 class="text-sm font-bold text-slate-900">storage/logs/security.log (Fail2ban Feed)</h3>
            </div>
            <div class="p-4 space-y-2 max-h-[600px] overflow-y-auto font-mono text-[11px]">
                @forelse($securityTail as $line)
                    <div class="p-2.5 rounded-lg bg-slate-50 border border-slate-200 text-slate-700 break-all">{{ $line }}</div>
                @empty
                    <div class="text-slate-500 text-xs">No Fail2ban security alerts logged yet.</div>
                @endforelse
            </div>
        </div>
    </div>
@endsection
