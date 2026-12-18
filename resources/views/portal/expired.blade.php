<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SSO Session Expired — BackupGuard</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-950 flex items-center justify-center p-4">
    <div class="noc-card max-w-md w-full p-8 text-center space-y-4">
        <div class="mx-auto h-12 w-12 rounded-xl bg-amber-500/15 border border-amber-500/30 flex items-center justify-center">
            <i data-lucide="clock" class="w-6 h-6 text-amber-400"></i>
        </div>
        <h1 class="text-lg font-bold text-white">Zero-Trust SSO Session Expired</h1>
        <p class="text-xs text-slate-400 leading-relaxed">
            {{ session('sso_error') ?? 'Your ephemeral single-use cPanel restore session has expired or was invalidated.' }}
            Please re-launch the Backup &amp; Restore icon from inside your cPanel dashboard.
        </p>
        <div class="pt-2">
            <a href="{{ route('login') }}" class="noc-btn-secondary text-xs">Administrator Sign In</a>
        </div>
    </div>
</body>
</html>
