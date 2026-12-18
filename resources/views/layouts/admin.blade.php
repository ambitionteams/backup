<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'NOC Control Plane') — BackupGuard</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|jetbrains-mono:400,500,600&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen flex bg-[#F4F7FB] text-slate-800">
    <!-- Left Sidebar (Crisp White & Royal Blue) -->
    <aside class="w-64 shrink-0 border-r border-slate-200 bg-white flex flex-col justify-between shadow-sm">
        <div>
            <div class="px-5 py-5 border-b border-slate-100 flex items-center gap-3">
                <div class="h-10 w-10 rounded-xl bg-gradient-to-br from-blue-600 to-indigo-600 flex items-center justify-center shadow-md shadow-blue-600/25">
                    <i data-lucide="shield-check" class="w-5 h-5 text-white"></i>
                </div>
                <div>
                    <div class="text-sm font-bold tracking-tight text-slate-900">BackupGuard</div>
                    <div class="text-[11px] font-mono font-semibold text-blue-600">RESTIC · BORG · WHM</div>
                </div>
            </div>

            <nav class="p-3.5 space-y-1">
                @php
                    $nav = [
                        ['route' => 'admin.dashboard', 'label' => 'NOC Telemetry', 'icon' => 'activity', 'pattern' => 'admin.dashboard'],
                        ['route' => 'admin.servers.index', 'label' => 'WHM Servers', 'icon' => 'server', 'pattern' => 'admin.servers.*'],
                        ['route' => 'admin.accounts.index', 'label' => 'cPanel Accounts', 'icon' => 'users', 'pattern' => 'admin.accounts.*'],
                        ['route' => 'admin.repositories.index', 'label' => 'Destinations', 'icon' => 'hard-drive', 'pattern' => 'admin.repositories.*'],
                        ['route' => 'admin.snapshots.index', 'label' => 'Snapshots & Restores', 'icon' => 'history', 'pattern' => 'admin.snapshots.*'],
                        ['route' => 'admin.security.ips.index', 'label' => 'IP Whitelist', 'icon' => 'shield-check', 'pattern' => 'admin.security.*'],
                        ['route' => 'admin.audit.index', 'label' => 'Security & Audit', 'icon' => 'lock', 'pattern' => 'admin.audit.*'],
                    ];
                @endphp

                @foreach($nav as $item)
                    @php $active = request()->routeIs($item['pattern']); @endphp
                    <a href="{{ route($item['route']) }}"
                       class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-sm font-medium transition {{ $active ? 'bg-blue-50 text-blue-700 border border-blue-200 shadow-sm font-semibold' : 'text-slate-600 hover:text-blue-700 hover:bg-slate-50' }}">
                        <i data-lucide="{{ $item['icon'] }}" class="w-4 h-4 {{ $active ? 'text-blue-600' : 'text-slate-400' }}"></i>
                        <span>{{ $item['label'] }}</span>
                    </a>
                @endforeach
            </nav>

            <div class="mx-3.5 mt-4 p-3.5 rounded-xl bg-gradient-to-br from-blue-50 to-sky-50 border border-blue-100">
                <div class="flex items-center gap-2 text-xs font-semibold text-blue-800">
                    <span class="h-2 w-2 rounded-full bg-emerald-500 animate-pulse"></span>
                    Zero-Downtime Baseline
                </div>
                <p class="mt-1.5 text-[11px] leading-relaxed text-slate-600">
                    <code class="text-blue-700 font-semibold">ionice -c 3</code> · <code class="text-blue-700 font-semibold">nice -n 19</code> · non-root runner · AES-256
                </p>
            </div>
        </div>

        <div class="p-4 border-t border-slate-100 space-y-3 bg-slate-50/70">
            <a href="{{ route('admin.srs.pdf') }}" class="noc-btn-secondary w-full text-xs">
                <i data-lucide="file-text" class="w-3.5 h-3.5 text-blue-600"></i>
                Download SRS PDF
            </a>
            <div class="flex items-center justify-between text-xs text-slate-600">
                <div class="truncate pr-2">
                    <div class="font-semibold text-slate-900 truncate">{{ auth()->user()?->name }}</div>
                    <div class="text-[11px] text-slate-500 truncate">{{ auth()->user()?->email }}</div>
                </div>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" title="Sign Out" class="p-2 rounded-lg hover:bg-rose-50 text-slate-500 hover:text-rose-600 transition">
                        <i data-lucide="log-out" class="w-4 h-4"></i>
                    </button>
                </form>
            </div>
        </div>
    </aside>

    <!-- Main Workspace -->
    <div class="flex-1 flex flex-col min-w-0">
        <header class="h-16 border-b border-slate-200/80 bg-white/90 backdrop-blur px-6 flex items-center justify-between sticky top-0 z-20">
            <div class="flex items-center gap-3">
                <h1 class="text-base font-bold text-slate-900">@yield('header', 'Control Plane')</h1>
                <span class="hidden sm:inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-[11px] font-mono font-medium bg-blue-50 border border-blue-200 text-blue-700">
                    7-Day Rolling Retention · &gt;20GB Auto-Guard
                </span>
            </div>
            <div class="flex items-center gap-3 text-xs font-mono text-slate-500">
                <span class="px-2.5 py-1 rounded-lg bg-slate-100 text-slate-700">IP: {{ request()->ip() }}</span>
                <span class="text-blue-600 font-semibold">{{ now()->format('Y-m-d H:i') }} UTC</span>
            </div>
        </header>

        <main class="flex-1 p-6 space-y-6 max-w-7xl w-full mx-auto">
            @php
                // Jobs left waiting for minutes mean no queue worker / cron is running.
                $stuckJobs = 0;
                if (config('queue.default') === 'database') {
                    try {
                        $jobsTable = \Illuminate\Support\Facades\DB::table(config('queue.connections.database.table', 'jobs'));
                        // A reserved job means a worker is alive and busy (e.g. a multi-hour
                        // backup); the rest are just waiting their turn, not stuck.
                        $workerBusy = (clone $jobsTable)->whereNotNull('reserved_at')->exists();
                        $stuckJobs = $workerBusy ? 0 : (clone $jobsTable)
                            ->whereNull('reserved_at')
                            ->where('available_at', '<', now()->subMinutes(3)->getTimestamp())
                            ->count();
                    } catch (\Throwable) {
                        $stuckJobs = 0;
                    }
                }
            @endphp
            @if($stuckJobs > 0)
                <div class="rounded-xl bg-amber-50 border border-amber-300 px-4 py-3 text-sm text-amber-900 space-y-1 shadow-sm">
                    <div class="flex items-center gap-2 font-semibold">
                        <i data-lucide="alert-triangle" class="w-4 h-4 text-amber-600 shrink-0"></i>
                        {{ $stuckJobs }} background job(s) have been waiting for more than 3 minutes: the background worker is not running.
                    </div>
                    <div>Add this cron job (cPanel → Cron Jobs, every minute):</div>
                    <code class="block p-2 bg-white border border-amber-200 rounded font-mono text-xs break-all">* * * * * cd {{ base_path() }} &amp;&amp; php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1</code>
                </div>
            @endif

            @if(session('status'))
                <div class="rounded-xl bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm text-emerald-800 flex items-center gap-2.5 shadow-sm">
                    <i data-lucide="check-circle-2" class="w-4 h-4 text-emerald-600 shrink-0"></i>
                    <span>{{ session('status') }}</span>
                </div>
            @endif

            @if($errors->any())
                <div class="rounded-xl bg-rose-50 border border-rose-200 px-4 py-3 text-sm text-rose-800 space-y-1 shadow-sm">
                    @foreach($errors->all() as $error)
                        <div class="flex items-center gap-2">
                            <i data-lucide="alert-triangle" class="w-4 h-4 text-rose-600 shrink-0"></i>
                            <span>{{ $error }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            @yield('content')
        </main>
    </div>
</body>
</html>
