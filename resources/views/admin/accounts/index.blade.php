@extends('layouts.admin')

@section('title', 'cPanel Accounts')
@section('header', 'cPanel Accounts & >20GB Quota Engine')

@section('content')
    <div x-data="{ overrideAccount: null, overrideName: '', overrideCurrent: false }" class="space-y-5">
        <!-- Filters & Search -->
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach(['all' => 'All Accounts', 'eligible' => 'Eligible', 'excluded' => 'Excluded >20GB', 'override' => 'Oversize Override', 'orphaned' => 'Orphaned (Soft-Deleted)'] as $key => $label)
                    <a href="{{ route('admin.accounts.index', ['filter' => $key, 'q' => $search]) }}"
                       class="px-3 py-1.5 rounded-lg text-xs font-medium transition {{ $filter === $key ? 'bg-cyan-500 text-slate-950 font-semibold' : 'bg-slate-900 text-slate-300 hover:bg-slate-800 border border-slate-800' }}">
                        {{ $label }}
                    </a>
                @endforeach
            </div>

            <form method="GET" action="{{ route('admin.accounts.index') }}" class="flex items-center gap-2">
                <input type="hidden" name="filter" value="{{ $filter }}">
                <input type="text" name="q" value="{{ $search }}" placeholder="Search username or domain..." class="noc-input w-64 py-1.5 text-xs">
                <button type="submit" class="noc-btn-secondary text-xs py-1.5">Search</button>
            </form>
        </div>

        <div class="noc-card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-slate-950/80 text-slate-400 font-mono uppercase text-[11px]">
                        <tr>
                            <th class="px-4 py-3">Account / Domain</th>
                            <th class="px-4 py-3">WHM Server</th>
                            <th class="px-4 py-3">Disk Usage</th>
                            <th class="px-4 py-3">FR-2 Eligibility</th>
                            <th class="px-4 py-3">Last Backup</th>
                            <th class="px-4 py-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-800/60">
                        @forelse($accounts as $account)
                            <tr class="hover:bg-slate-900/40">
                                <td class="px-4 py-3">
                                    <div class="font-semibold text-white">{{ $account->username }}</div>
                                    <div class="text-[11px] text-slate-400">{{ $account->domain }}</div>
                                </td>
                                <td class="px-4 py-3 font-mono text-slate-300">{{ $account->whmServer?->name }}</td>
                                <td class="px-4 py-3 font-mono">
                                    <span class="{{ $account->disk_used_mb > ($account->whmServer?->account_size_limit_mb ?? 20480) ? 'text-amber-300 font-semibold' : 'text-slate-200' }}">
                                        {{ number_format($account->disk_used_mb) }} MB
                                    </span>
                                    <div class="text-[11px] text-slate-500">({{ $account->diskUsedGb() }} GB)</div>
                                </td>
                                <td class="px-4 py-3">
                                    @if($account->trashed())
                                        <span class="px-2 py-0.5 rounded bg-slate-800 text-slate-400 font-mono text-[11px]">Orphaned</span>
                                    @elseif($account->is_excluded_by_size && ! $account->allow_oversize_override)
                                        <span class="px-2 py-0.5 rounded bg-amber-500/15 text-amber-300 border border-amber-500/30 font-mono text-[11px]">EXCEEDS_20GB</span>
                                    @elseif($account->allow_oversize_override)
                                        <span class="px-2 py-0.5 rounded bg-indigo-500/15 text-indigo-300 border border-indigo-500/30 font-mono text-[11px]">OVERRIDE_ACTIVE</span>
                                    @else
                                        <span class="px-2 py-0.5 rounded bg-emerald-500/15 text-emerald-300 border border-emerald-500/30 font-mono text-[11px]">ELIGIBLE</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-slate-400 font-mono">
                                    {{ $account->last_backup_at ? $account->last_backup_at->diffForHumans() : 'Never' }}
                                    <div class="text-[11px] text-slate-500">{{ $account->snapshots_count }} snapshots</div>
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <div class="inline-flex items-center gap-1.5">
                                        @if(! $account->trashed())
                                            <form method="POST" action="{{ route('admin.accounts.backup', $account) }}">
                                                @csrf
                                                <button type="submit" class="noc-btn-secondary text-[11px] py-1 px-2.5">Backup</button>
                                            </form>
                                            <button type="button"
                                                    @click="overrideAccount = '{{ $account->id }}'; overrideName = '{{ $account->username }}'; overrideCurrent = {{ $account->allow_oversize_override ? 'true' : 'false' }}"
                                                    class="noc-btn-secondary text-[11px] py-1 px-2.5">
                                                Override
                                            </button>
                                            <form method="POST" action="{{ route('admin.accounts.sso-preview', $account) }}" target="_blank">
                                                @csrf
                                                <button type="submit" class="noc-btn-primary text-[11px] py-1 px-2.5">SSO Portal</button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-8 text-center text-slate-500">No cPanel accounts match the current filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="px-4 py-3 border-t border-slate-800/80">
                {{ $accounts->links() }}
            </div>
        </div>

        <!-- Oversize Override Modal (FR-2.3) -->
        <div x-show="overrideAccount !== null" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4">
            <div class="noc-card max-w-md w-full p-6 space-y-4 border-cyan-500/40">
                <h3 class="text-sm font-semibold text-white">FR-2.3 Oversize Whitelist Override — <span class="text-cyan-400 font-mono" x-text="overrideName"></span></h3>
                <p class="text-xs text-slate-400">All overrides require a mandatory justification recorded in the immutable <code class="text-slate-200">audit_logs</code> table.</p>
                <form method="POST" :action="'/admin/accounts/' + overrideAccount + '/override-oversize'" class="space-y-4">
                    @csrf
                    <div>
                        <label class="block text-xs text-slate-300 mb-1">Override Decision</label>
                        <select name="allow_oversize_override" class="noc-input" x-model="overrideCurrent">
                            <option value="1">Enable Oversize Backup Override</option>
                            <option value="0">Revoke Override (Enforce 20GB Cap)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs text-slate-300 mb-1">Mandatory Justification Note</label>
                        <textarea name="justification" rows="3" required minlength="10" class="noc-input" placeholder="Ticket # / SLA approval reason..."></textarea>
                    </div>
                    <div class="flex justify-end gap-2">
                        <button type="button" @click="overrideAccount = null" class="noc-btn-secondary">Cancel</button>
                        <button type="submit" class="noc-btn-primary">Record Override</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection
