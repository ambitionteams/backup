@extends('layouts.admin')

@section('title', 'IP Whitelist')
@section('header', 'Admin Panel IP Whitelist')

@section('content')
    <div class="space-y-6">
        <p class="text-xs text-slate-500">
            The admin panel and its login page open only from the IPs listed here. From any other IP they show "Access denied".
            Add the public IP of every office, home or computer you manage backups from.
        </p>

        <div class="noc-card p-5 flex flex-col md:flex-row md:items-center justify-between gap-4 {{ $currentIpAllowed ? '' : 'border-amber-300 bg-amber-50/40' }}">
            <div>
                <div class="text-xs font-semibold text-slate-500 uppercase tracking-wide">You are connected from</div>
                <div class="mt-1 font-mono text-lg font-bold text-slate-900">{{ $currentIp }}</div>
                <div class="mt-1 text-xs {{ $currentIpAllowed ? 'text-emerald-700' : 'text-amber-700' }}">
                    {{ $currentIpAllowed ? 'This IP is whitelisted.' : 'This IP is not in the list yet.' }}
                </div>
            </div>
            @unless($currentIpAllowed)
                <form method="POST" action="{{ route('admin.security.ips.store') }}">
                    @csrf
                    <input type="hidden" name="cidr" value="{{ $currentIp }}">
                    <input type="hidden" name="label" value="Added from the panel">
                    <button class="noc-btn-primary"><i data-lucide="plus" class="w-4 h-4"></i> Whitelist my current IP</button>
                </form>
            @endunless
        </div>

        <div class="noc-card p-5">
            <h3 class="text-sm font-bold text-slate-900 mb-3">Add an IP or range</h3>
            <form method="POST" action="{{ route('admin.security.ips.store') }}" class="grid grid-cols-1 md:grid-cols-3 gap-4 items-end">
                @csrf
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">IP address or range</label>
                    <input type="text" name="cidr" value="{{ old('cidr') }}" required class="noc-input font-mono" placeholder="203.0.113.7 or 203.0.113.0/24">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Label <span class="font-normal text-slate-400">(optional)</span></label>
                    <input type="text" name="label" value="{{ old('label') }}" maxlength="100" class="noc-input" placeholder="Office, Home, Laptop…">
                </div>
                <div>
                    <button class="noc-btn-primary w-full"><i data-lucide="shield-check" class="w-4 h-4"></i> Add to whitelist</button>
                </div>
            </form>
            <p class="mt-3 text-[11px] text-slate-500">
                A single IP is saved as <code>/32</code>. If your internet provider changes your IP often, whitelist its range (for example <code>/24</code>) or add the new IP from the server with
                <code>php artisan admin:allow-ip NEW.IP</code>.
            </p>
        </div>

        <div class="noc-card overflow-hidden">
            <div class="px-5 py-3.5 border-b border-slate-100 bg-gradient-to-r from-blue-50/60 to-white">
                <h3 class="text-sm font-bold text-slate-900">Whitelisted IPs</h3>
            </div>
            <div class="divide-y divide-slate-100">
                @forelse($entries as $entry)
                    <div class="p-4 flex items-center justify-between gap-4">
                        <div class="min-w-0">
                            <div class="font-mono text-sm font-semibold text-slate-900">{{ $entry->cidr }}</div>
                            <div class="text-xs text-slate-500">
                                {{ $entry->label ?: 'No label' }} · added {{ $entry->created_at?->diffForHumans() }}{{ $entry->added_by ? ' by '.$entry->added_by : '' }}
                            </div>
                        </div>
                        <form method="POST" action="{{ route('admin.security.ips.destroy', $entry) }}" onsubmit="return confirm('Remove {{ $entry->cidr }} from the whitelist?');">
                            @csrf
                            @method('DELETE')
                            <button class="noc-btn-secondary text-xs text-rose-700"><i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Remove</button>
                        </form>
                    </div>
                @empty
                    <div class="p-6 text-sm text-slate-500">No IPs saved from the panel yet.</div>
                @endforelse

                @foreach($envEntries as $cidr)
                    <div class="p-4 flex items-center justify-between gap-4 bg-slate-50/60">
                        <div>
                            <div class="font-mono text-sm font-semibold text-slate-900">{{ $cidr }}</div>
                            <div class="text-xs text-slate-500">From ADMIN_ALLOWED_CIDRS in .env (edit the file on the server to change it)</div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
@endsection
