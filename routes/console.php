<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('backup:health-check')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('backup:recover-stale')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('backup:sync-accounts')->everySixHours()->withoutOverlapping();
// Backup times are in the clients' local time (default India, 02:00 = quiet night hours).
$tz = config('backupserver.schedule_timezone', 'Asia/Kolkata');
$at = config('backupserver.backup_time', '02:00');
Schedule::command('backup:dispatch-scheduled')->dailyAt($at)->timezone($tz)->withoutOverlapping();
// Prune and integrity checks are heavy: run them at night before the backups (never in
// client daytime). They queue behind/alongside backups and share the server slot.
Schedule::command('backup:prune-7day-retention')->dailyAt('23:30')->timezone($tz)->withoutOverlapping();
Schedule::command('backup:verify-integrity')->dailyAt('00:30')->timezone($tz)->withoutOverlapping();

// Queue workers started by the scheduler, so shared hosting needs only ONE cron line:
//   * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
// Each worker exits when its queues are empty; the next minute starts it again.
// Setup/sync jobs get their own worker so they never wait behind a long backup.
Schedule::command('queue:work --queue=maintenance --stop-when-empty --sleep=3')
    ->everyMinute()->withoutOverlapping(30)->runInBackground();
Schedule::command('queue:work --queue=backups-high,backups-default --stop-when-empty --sleep=3')
    ->everyMinute()->withoutOverlapping(740)->runInBackground();
