<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SSO Session Expired — BackupGuard</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-gradient-to-br from-blue-50 via-white to-sky-100 flex items-center justify-center p-4">
    <div class="noc-card max-w-md w-full p-8 text-center space-y-4 shadow-xl shadow-blue-900/10">
        <div class="mx-auto h-12 w-12 rounded-xl bg-amber-50 border border-amber-200 flex items-center justify-center">
            <i data-lucide="clock" class="w-6 h-6 text-amber-600"></i>
        </div>
        <h1 class="text-lg font-bold text-slate-900">Zero-Trust SSO Session Expired</h1>
        <p class="text-xs text-slate-600 leading-relaxed">
            {{ session('sso_error') ?? 'Your ephemeral single-use cPanel restore session has expired or was invalidated.' }}
            Please re-launch the Backup &amp; Restore icon from inside your cPanel dashboard.
        </p>
        <div class="pt-2">
            <a href="{{ route('login') }}" class="noc-btn-primary text-xs">Administrator Sign In</a>
        </div>
    </div>
</body>
</html>
