@extends('layouts.admin')

@section('title', 'cPanel Accounts')
@section('header', 'cPanel Accounts & >20GB Quota Engine')

@section('content')
    <div x-data="{ overrideAccount: null, overrideName: '', overrideCurrent: false }" class="space-y-5">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach(['all' => 'All Accounts', 'eligible' => 'Eligible', 'excluded' => 'Excluded >20GB', 'override' => 'Oversize Override', 'orphaned' => 'Orphaned (Soft-Deleted)', 'in_progress' => 'Backup in progress', 'failed' => 'Backup failed'] as $key => $label)
                    <a href="{{ route('admin.accounts.index', ['filter' => $key, 'q' => $search]) }}"
                       class="px-3.5 py-1.5 rounded-xl text-xs font-semibold transition {{ $filter === $key ? 'bg-blue-600 text-white shadow-sm shadow-blue-600/25' : 'bg-white text-slate-600 hover:bg-blue-50 hover:text-blue-700 border border-slate-200' }}">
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
                    <thead class="bg-slate-50 text-slate-500 font-mono uppercase text-[11px] border-b border-slate-200">
                        <tr>
                            <th class="px-4 py-3">Account / Domain</th>
                            <th class="px-4 py-3">WHM Server</th>
                            <th class="px-4 py-3">Disk Usage</th>
                            <th class="px-4 py-3">FR-2 Eligibility</th>
                            <th class="px-4 py-3">Last Backup</th>
                            <th class="px-4 py-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($accounts as $account)
                            <tr class="hover:bg-blue-50/30">
                                <td class="px-4 py-3">
                                    <div class="font-bold text-slate-900">{{ $account->username }}</div>
                                    <div class="text-[11px] text-slate-500">{{ $account->domain }}</div>
                                </td>
                                <td class="px-4 py-3 font-mono text-slate-600">{{ $account->whmServer?->name }}</td>
                                <td class="px-4 py-3 font-mono">
                                    <span class="{{ $account->disk_used_mb > ($account->whmServer?->account_size_limit_mb ?? 20480) ? 'text-amber-600 font-bold' : 'text-slate-800 font-medium' }}">
                                        {{ number_format($account->disk_used_mb) }} MB
                                    </span>
                                    <div class="text-[11px] text-slate-400">({{ $account->diskUsedGb() }} GB)</div>
                                </td>
                                <td class="px-4 py-3">
                                    @if($account->trashed())
                                        <span class="px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-600 font-mono text-[11px]">Orphaned</span>
                                    @elseif($account->is_excluded_by_size && ! $account->allow_oversize_override)
                                        <span class="px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-700 border border-amber-200 font-mono font-semibold text-[11px]">{{ $account->exclusion_reason === \App\Services\Domain\AccountFilterService::BELOW_MIN_REASON ? 'SKIPPED: UNDER SIZE' : 'EXCEEDS_20GB' }}</span>
                                    @elseif($account->allow_oversize_override)
                                        <span class="px-2.5 py-0.5 rounded-full bg-indigo-50 text-indigo-700 border border-indigo-200 font-mono font-semibold text-[11px]">OVERRIDE_ACTIVE</span>
                                    @else
                                        <span class="px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 font-mono font-semibold text-[11px]">ELIGIBLE</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-slate-500 font-mono max-w-xs">
                                    @include('admin.partials.backup-status', ['account' => $account])
                                    <div>{{ $account->last_backup_at ? 'Last OK: '.$account->last_backup_at->diffForHumans() : 'Never backed up' }}</div>
                                    <div class="text-[11px] text-slate-400">{{ $account->snapshots_count }} snapshots</div>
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
            <div class="px-4 py-3 border-t border-slate-100">
                {{ $accounts->links() }}
            </div>
        </div>

        <!-- Oversize Override Modal -->
        <div x-show="overrideAccount !== null" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 backdrop-blur-sm p-4">
            <div class="noc-card max-w-md w-full p-6 space-y-4 border-blue-200 shadow-2xl">
                <h3 class="text-sm font-bold text-slate-900">FR-2.3 Oversize Whitelist Override — <span class="text-blue-600 font-mono" x-text="overrideName"></span></h3>
                <p class="text-xs text-slate-500">All overrides require a mandatory justification recorded in the immutable <code class="text-slate-800 font-semibold">audit_logs</code> table.</p>
                <form method="POST" :action="'/admin/accounts/' + overrideAccount + '/override-oversize'" class="space-y-4">
                    @csrf
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Override Decision</label>
                        <select name="allow_oversize_override" class="noc-input" x-model="overrideCurrent">
                            <option value="1">Enable Oversize Backup Override</option>
                            <option value="0">Revoke Override (Enforce 20GB Cap)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Mandatory Justification Note</label>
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
