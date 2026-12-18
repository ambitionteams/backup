@extends('layouts.admin')

@section('title', 'Snapshots & Restores')
@section('header', 'Snapshots, Integrity Verification & Rollback Points')

@section('content')
    <div class="flex items-center justify-between">
        <p class="text-xs text-slate-400">Strict 7-day rolling retention aborts automatically if fewer than 1 verified snapshot exists.</p>
        <form method="POST" action="{{ route('admin.snapshots.prune-all') }}">
            @csrf
            <button type="submit" class="noc-btn-secondary text-xs">
                <i data-lucide="scissors" class="w-3.5 h-3.5 text-amber-400"></i>
                Run 7-Day Retention Prune
            </button>
        </form>
    </div>

    <div class="noc-card overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/80 text-slate-400 font-mono uppercase text-[11px]">
                    <tr>
                        <th class="px-4 py-3">Snapshot</th>
                        <th class="px-4 py-3">Account</th>
                        <th class="px-4 py-3">Vault</th>
                        <th class="px-4 py-3">Size / Duration</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Captured</th>
                        <th class="px-4 py-3 text-right">Verify</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800/60">
                    @foreach($snapshots as $snap)
                        <tr class="hover:bg-slate-900/40">
                            <td class="px-4 py-3 font-mono">
                                <span class="text-cyan-300">{{ $snap->short_id }}</span>
                                @if($snap->is_rollback_point)
                                    <span class="ml-1.5 px-1.5 py-0.5 rounded bg-indigo-500/20 text-indigo-300 text-[10px]">ROLLBACK</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 font-medium text-white">{{ $snap->cpanelAccount?->username }}</td>
                            <td class="px-4 py-3 text-slate-300">{{ $snap->storageRepository?->name }}</td>
                            <td class="px-4 py-3 font-mono text-slate-300">{{ $snap->formattedSize() }} · {{ $snap->duration_seconds }}s</td>
                            <td class="px-4 py-3">
                                <span class="px-2 py-0.5 rounded-full text-[11px] {{ $snap->status === 'verified' ? 'bg-emerald-500/15 text-emerald-300' : 'bg-rose-500/15 text-rose-300' }}">
                                    {{ ucfirst($snap->status) }}
                                </span>
                            </td>
                            <td class="px-4 py-3 font-mono text-slate-400">{{ $snap->snapshot_time?->format('Y-m-d H:i') }}</td>
                            <td class="px-4 py-3 text-right">
                                <form method="POST" action="{{ route('admin.snapshots.verify', $snap) }}">
                                    @csrf
                                    <button type="submit" class="noc-btn-secondary text-[11px] py-1 px-2.5">Verify Checksum</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="px-4 py-3 border-t border-slate-800/80">{{ $snapshots->links() }}</div>
    </div>

    <!-- Restore Requests Table -->
    <div class="noc-card overflow-hidden">
        <div class="px-5 py-3.5 border-b border-slate-800/80">
            <h3 class="text-sm font-semibold text-white">Recent Restore Requests &amp; Pre-Restore Rollback Points</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/80 text-slate-400 font-mono uppercase text-[11px]">
                    <tr>
                        <th class="px-4 py-3">Account</th>
                        <th class="px-4 py-3">Module</th>
                        <th class="px-4 py-3">Mode</th>
                        <th class="px-4 py-3">Rollback Point</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Initiator IP</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800/60">
                    @forelse($restores as $req)
                        <tr>
                            <td class="px-4 py-3 text-white font-medium">{{ $req->cpanelAccount?->username }}</td>
                            <td class="px-4 py-3 font-mono text-cyan-300">{{ $req->restore_type }}</td>
                            <td class="px-4 py-3 font-mono text-slate-300">{{ $req->restore_mode }}</td>
                            <td class="px-4 py-3 font-mono text-indigo-300">{{ $req->rollbackSnapshot?->short_id ?? '—' }}</td>
                            <td class="px-4 py-3 font-mono">{{ $req->status }}</td>
                            <td class="px-4 py-3 font-mono text-slate-400">{{ $req->initiated_by_ip }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-6 text-center text-slate-500">No restore jobs queued yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
