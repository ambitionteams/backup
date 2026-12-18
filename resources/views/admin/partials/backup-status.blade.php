@php
    $st = $account->last_backup_status;
    $badge = [
        'verified' => ['OK', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
        'failed' => ['FAILED', 'bg-rose-50 text-rose-700 border-rose-200'],
        'running' => ['RUNNING', 'bg-blue-50 text-blue-700 border-blue-200'],
        'queued' => ['QUEUED', 'bg-slate-50 text-slate-600 border-slate-200'],
        'waiting' => ['WAITING (LOAD)', 'bg-amber-50 text-amber-700 border-amber-200'],
        'skipped' => ['SKIPPED', 'bg-slate-50 text-slate-500 border-slate-200'],
    ][$st] ?? null;
@endphp
@if($badge)
    <span class="inline-block px-2 py-0.5 rounded-md border text-[10px] font-semibold {{ $badge[1] }}">{{ $badge[0] }}</span>
    @if($st === 'running' && $account->last_backup_attempt_at)
        <span class="text-[11px] text-slate-400">since {{ $account->last_backup_attempt_at->diffForHumans(null, true) }}</span>
    @endif
@endif
@if($account->last_backup_error)
    <details class="mt-1 text-[11px] {{ $st === 'failed' ? 'text-rose-700' : 'text-slate-500' }}">
        <summary class="cursor-pointer">{{ \Illuminate\Support\Str::limit(\App\Jobs\RunAccountBackupJob::errorSummary($account->last_backup_error), 90) }}</summary>
        <pre class="mt-1 p-2 bg-slate-50 border border-slate-200 rounded whitespace-pre-wrap break-words font-mono text-[11px]">{{ $account->last_backup_error }}@if($account->last_backup_attempt_at)

Attempt: {{ $account->last_backup_attempt_at->format('Y-m-d H:i') }} UTC @endif</pre>
    </details>
@endif
