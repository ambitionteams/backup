<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Sign In — BackupGuard NOC</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|jetbrains-mono:400,500&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-950 flex items-center justify-center p-4 relative overflow-hidden">
    <div class="absolute inset-0 bg-[radial-gradient(circle_at_top,_rgba(6,182,212,0.14),_transparent_55%)] pointer-events-none"></div>

    <div class="w-full max-w-md noc-card p-8 relative z-10 border-slate-800">
        <div class="flex items-center gap-3 mb-6">
            <div class="h-11 w-11 rounded-xl bg-gradient-to-br from-cyan-400 to-blue-600 flex items-center justify-center shadow-lg shadow-cyan-500/20">
                <i data-lucide="shield-check" class="w-6 h-6 text-slate-950"></i>
            </div>
            <div>
                <h1 class="text-lg font-bold text-white">BackupGuard Control Plane</h1>
                <p class="text-xs font-mono text-cyan-400">Multi-Server WHM · Restic / Borg</p>
            </div>
        </div>

        @if($errors->any())
            <div class="mb-5 rounded-lg bg-rose-950/60 border border-rose-500/40 p-3 text-xs text-rose-200 space-y-1">
                @foreach($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('login.attempt') }}" class="space-y-4">
            @csrf
            <div>
                <label class="block text-xs font-medium text-slate-300 mb-1.5">Administrator Email</label>
                <input type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username"
                       class="noc-input" placeholder="admin@backupserver.local">
            </div>

            <div>
                <label class="block text-xs font-medium text-slate-300 mb-1.5">Password</label>
                <input type="password" name="password" required autocomplete="current-password"
                       class="noc-input" placeholder="••••••••••••">
            </div>

            <div class="flex items-center justify-between text-xs">
                <label class="inline-flex items-center gap-2 text-slate-400">
                    <input type="checkbox" name="remember" class="rounded bg-slate-900 border-slate-700 text-cyan-500 focus:ring-cyan-500">
                    <span>Remember session</span>
                </label>
                <span class="font-mono text-slate-500">IP: {{ request()->ip() }}</span>
            </div>

            <button type="submit" class="noc-btn-primary w-full py-2.5">
                <i data-lucide="lock" class="w-4 h-4"></i>
                Authenticate to Control Plane
            </button>
        </form>

        <div class="mt-6 pt-5 border-t border-slate-800/80 grid grid-cols-3 gap-2 text-center text-[11px] font-mono text-slate-400">
            <div class="bg-slate-950/70 rounded-lg py-2 px-1 border border-slate-800/60">SQLi-Hardened</div>
            <div class="bg-slate-950/70 rounded-lg py-2 px-1 border border-slate-800/60">Fail2ban Guard</div>
            <div class="bg-slate-950/70 rounded-lg py-2 px-1 border border-slate-800/60">AES-256 Vault</div>
        </div>
    </div>
</body>
</html>
