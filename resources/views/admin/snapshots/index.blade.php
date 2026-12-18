@extends('layouts.admin')

@section('title', 'Snapshots & Restores')
@section('header', 'Snapshots, Integrity Verification & Rollback Points')

@section('content')
    <div class="flex items-center justify-between">
        <p class="text-xs text-slate-500">Strict 7-day rolling retention aborts automatically if fewer than 1 verified snapshot exists.</p>
        <form method="POST" action="{{ route('admin.snapshots.prune-all') }}">
            @csrf
            <button type="submit" class="noc-btn-secondary text-xs">
                <i data-lucide="scissors" class="w-3.5 h-3.5 text-amber-600"></i>
                Run 7-Day Retention Prune
            </button>
        </form>
    </div>

    <div class="noc-card overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-50 text-slate-500 font-mono uppercase text-[11px] border-b border-slate-200">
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
                <tbody class="divide-y divide-slate-100">
                    @foreach($snapshots as $snap)
                        <tr class="hover:bg-blue-50/30">
                            <td class="px-4 py-3 font-mono">
                                <span class="text-blue-600 font-semibold">{{ $snap->short_id }}</span>
                                @if($snap->is_rollback_point)
                                    <span class="ml-1.5 px-1.5 py-0.5 rounded bg-indigo-50 text-indigo-700 border border-indigo-200 text-[10px] font-semibold">ROLLBACK</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 font-semibold text-slate-900">{{ $snap->cpanelAccount?->username }}</td>
                            <td class="px-4 py-3 text-slate-600">{{ $snap->storageRepository?->name }}</td>
                            <td class="px-4 py-3 font-mono text-slate-700">{{ $snap->formattedSize() }} · {{ $snap->duration_seconds }}s</td>
                            <td class="px-4 py-3">
                                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold {{ $snap->status === 'verified' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200' }}">
                                    {{ ucfirst($snap->status) }}
                                </span>
                                @if($snap->error_message)
                                    <div class="mt-1 text-[11px] text-rose-700 max-w-xs break-words" title="{{ $snap->error_message }}">{{ \Illuminate\Support\Str::limit(\App\Jobs\RunAccountBackupJob::errorSummary(\App\Jobs\RunAccountBackupJob::errorText($snap->error_message)), 160) }}</div>
                                @endif
                                <span class="hidden">
                                </span>
                            </td>
                            <td class="px-4 py-3 font-mono text-slate-500">{{ $snap->snapshot_time?->format('Y-m-d H:i') }}</td>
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
        <div class="px-4 py-3 border-t border-slate-100">{{ $snapshots->links() }}</div>
    </div>

    <div class="noc-card overflow-hidden">
        <div class="px-5 py-3.5 border-b border-slate-100 bg-gradient-to-r from-blue-50/60 to-white">
            <h3 class="text-sm font-bold text-slate-900">Recent Restore Requests &amp; Pre-Restore Rollback Points</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-50 text-slate-500 font-mono uppercase text-[11px] border-b border-slate-200">
                    <tr>
                        <th class="px-4 py-3">Account</th>
                        <th class="px-4 py-3">Module</th>
                        <th class="px-4 py-3">Mode</th>
                        <th class="px-4 py-3">Rollback Point</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Initiator IP</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($restores as $req)
                        <tr>
                            <td class="px-4 py-3 text-slate-900 font-semibold">{{ $req->cpanelAccount?->username }}</td>
                            <td class="px-4 py-3 font-mono text-blue-600 font-medium">{{ $req->restore_type }}</td>
                            <td class="px-4 py-3 font-mono text-slate-600">{{ $req->restore_mode }}</td>
                            <td class="px-4 py-3 font-mono text-indigo-600">{{ $req->rollbackSnapshot?->short_id ?? '—' }}</td>
                            <td class="px-4 py-3 font-mono text-slate-800">{{ $req->status }}</td>
                            <td class="px-4 py-3 font-mono text-slate-500">{{ $req->initiated_by_ip }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-6 text-center text-slate-500">No restore jobs queued yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
