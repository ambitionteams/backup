<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'NOC Control Plane') — BackupGuard</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|jetbrains-mono:400,500,600&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen flex bg-slate-950 text-slate-100">
    <!-- Left Sidebar -->
    <aside class="w-64 shrink-0 border-r border-slate-800/80 bg-slate-950 flex flex-col justify-between">
        <div>
            <div class="px-5 py-5 border-b border-slate-800/80 flex items-center gap-3">
                <div class="h-9 w-9 rounded-lg bg-gradient-to-br from-cyan-400 to-blue-600 flex items-center justify-center shadow-lg shadow-cyan-500/20">
                    <i data-lucide="shield-check" class="w-5 h-5 text-slate-950"></i>
                </div>
                <div>
                    <div class="text-sm font-bold tracking-tight text-white">BackupGuard</div>
                    <div class="text-[11px] font-mono text-cyan-400">RESTIC · BORG · WHM</div>
                </div>
            </div>

            <nav class="p-3 space-y-1">
                @php
                    $nav = [
                        ['route' => 'admin.dashboard', 'label' => 'NOC Telemetry', 'icon' => 'activity', 'pattern' => 'admin.dashboard'],
                        ['route' => 'admin.servers.index', 'label' => 'WHM Servers', 'icon' => 'server', 'pattern' => 'admin.servers.*'],
                        ['route' => 'admin.accounts.index', 'label' => 'cPanel Accounts', 'icon' => 'users', 'pattern' => 'admin.accounts.*'],
                        ['route' => 'admin.repositories.index', 'label' => 'Storage Vaults', 'icon' => 'hard-drive', 'pattern' => 'admin.repositories.*'],
                        ['route' => 'admin.snapshots.index', 'label' => 'Snapshots & Restores', 'icon' => 'history', 'pattern' => 'admin.snapshots.*'],
                        ['route' => 'admin.audit.index', 'label' => 'Security & Audit', 'icon' => 'lock', 'pattern' => 'admin.audit.*'],
                    ];
                @endphp

                @foreach($nav as $item)
                    @php $active = request()->routeIs($item['pattern']); @endphp
                    <a href="{{ route($item['route']) }}"
                       class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition {{ $active ? 'bg-cyan-500/10 text-cyan-300 border border-cyan-500/30' : 'text-slate-400 hover:text-slate-100 hover:bg-slate-900' }}">
                        <i data-lucide="{{ $item['icon'] }}" class="w-4 h-4"></i>
                        <span>{{ $item['label'] }}</span>
                    </a>
                @endforeach
            </nav>

            <div class="mx-3 mt-4 p-3 rounded-xl bg-emerald-950/30 border border-emerald-500/20">
                <div class="flex items-center gap-2 text-xs font-semibold text-emerald-300">
                    <span class="h-2 w-2 rounded-full bg-emerald-400 animate-pulse"></span>
                    Zero-Downtime Baseline
                </div>
                <p class="mt-1.5 text-[11px] leading-relaxed text-slate-400">
                    <code class="text-emerald-300">ionice -c 3</code> · <code class="text-emerald-300">nice -n 19</code> · non-root runner · AES-256 + SHA-256/BLAKE2b
                </p>
            </div>
        </div>

        <div class="p-4 border-t border-slate-800/80 space-y-3">
            <a href="{{ route('admin.srs.pdf') }}" class="noc-btn-secondary w-full text-xs">
                <i data-lucide="file-text" class="w-3.5 h-3.5 text-cyan-400"></i>
                Download SRS PDF
            </a>
            <div class="flex items-center justify-between text-xs text-slate-400">
                <div class="truncate pr-2">
                    <div class="font-medium text-slate-200 truncate">{{ auth()->user()?->name }}</div>
                    <div class="text-[11px] text-slate-500 truncate">{{ auth()->user()?->email }}</div>
                </div>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" title="Sign Out" class="p-1.5 rounded-lg hover:bg-slate-800 text-slate-400 hover:text-rose-400 transition">
                        <i data-lucide="log-out" class="w-4 h-4"></i>
                    </button>
                </form>
            </div>
        </div>
    </aside>

    <!-- Main Workspace -->
    <div class="flex-1 flex flex-col min-w-0">
        <header class="h-14 border-b border-slate-800/80 bg-slate-950/80 backdrop-blur px-6 flex items-center justify-between sticky top-0 z-20">
            <div class="flex items-center gap-3">
                <h1 class="text-sm font-semibold text-white">@yield('header', 'Control Plane')</h1>
                <span class="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-mono bg-slate-900 border border-slate-800 text-slate-400">
                    7-Day Rolling Retention · >20GB Auto-Guard
                </span>
            </div>
            <div class="flex items-center gap-3 text-xs font-mono text-slate-400">
                <span>IP: {{ request()->ip() }}</span>
                <span class="text-slate-700">|</span>
                <span class="text-cyan-400">{{ now()->format('Y-m-d H:i') }} UTC</span>
            </div>
        </header>

        <main class="flex-1 p-6 space-y-6 max-w-7xl w-full mx-auto">
            @if(session('status'))
                <div class="rounded-xl bg-emerald-950/50 border border-emerald-500/40 px-4 py-3 text-sm text-emerald-200 flex items-center gap-2.5">
                    <i data-lucide="check-circle-2" class="w-4 h-4 text-emerald-400 shrink-0"></i>
                    <span>{{ session('status') }}</span>
                </div>
            @endif

            @if($errors->any())
                <div class="rounded-xl bg-rose-950/50 border border-rose-500/40 px-4 py-3 text-sm text-rose-200 space-y-1">
                    @foreach($errors->all() as $error)
                        <div class="flex items-center gap-2">
                            <i data-lucide="alert-triangle" class="w-4 h-4 text-rose-400 shrink-0"></i>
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
