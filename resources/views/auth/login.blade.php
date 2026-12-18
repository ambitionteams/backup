<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Sign In — BackupGuard NOC</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|jetbrains-mono:400,500&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-gradient-to-br from-blue-50 via-white to-sky-100 flex items-center justify-center p-4 relative overflow-hidden">
    <div class="absolute -top-24 -right-24 h-96 w-96 rounded-full bg-blue-200/40 blur-3xl pointer-events-none"></div>
    <div class="absolute -bottom-24 -left-24 h-96 w-96 rounded-full bg-sky-200/40 blur-3xl pointer-events-none"></div>

    <div class="w-full max-w-md bg-white rounded-2xl border border-slate-200 shadow-xl shadow-blue-900/10 p-8 relative z-10">
        <div class="flex items-center gap-3.5 mb-6">
            <div class="h-12 w-12 rounded-xl bg-gradient-to-br from-blue-600 to-indigo-600 flex items-center justify-center shadow-lg shadow-blue-600/25">
                <i data-lucide="shield-check" class="w-6 h-6 text-white"></i>
            </div>
            <div>
                <h1 class="text-lg font-bold text-slate-900">BackupGuard Control Plane</h1>
                <p class="text-xs font-mono font-semibold text-blue-600">Multi-Server WHM · Restic / Borg</p>
            </div>
        </div>

        @if($errors->any())
            <div class="mb-5 rounded-xl bg-rose-50 border border-rose-200 p-3 text-xs text-rose-700 space-y-1">
                @foreach($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('login.attempt') }}" class="space-y-4">
            @csrf
            <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Administrator Email</label>
                <input type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username"
                       class="noc-input" placeholder="admin@backupserver.local">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Password</label>
                <input type="password" name="password" required autocomplete="current-password"
                       class="noc-input" placeholder="••••••••••••">
            </div>

            <div class="flex items-center justify-between text-xs">
                <label class="inline-flex items-center gap-2 text-slate-600">
                    <input type="checkbox" name="remember" class="rounded bg-white border-slate-300 text-blue-600 focus:ring-blue-500">
                    <span>Remember session</span>
                </label>
                <span class="font-mono text-slate-500">IP: {{ request()->ip() }}</span>
            </div>

            <button type="submit" class="noc-btn-primary w-full py-2.5">
                <i data-lucide="lock" class="w-4 h-4"></i>
                Authenticate to Control Plane
            </button>
        </form>

        <div class="mt-6 pt-5 border-t border-slate-100 grid grid-cols-3 gap-2 text-center text-[11px] font-mono font-medium text-blue-700">
            <div class="bg-blue-50 rounded-lg py-2 px-1 border border-blue-100">SQLi-Hardened</div>
            <div class="bg-blue-50 rounded-lg py-2 px-1 border border-blue-100">Fail2ban Guard</div>
            <div class="bg-blue-50 rounded-lg py-2 px-1 border border-blue-100">AES-256 Vault</div>
        </div>
    </div>
</body>
</html>
