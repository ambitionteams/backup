<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('backup:health-check')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('backup:sync-accounts')->everySixHours()->withoutOverlapping();
Schedule::command('backup:dispatch-scheduled')->dailyAt('02:00')->withoutOverlapping();
Schedule::command('backup:prune-7day-retention')->dailyAt('04:30')->withoutOverlapping();
Schedule::command('backup:verify-integrity')->dailyAt('05:30')->withoutOverlapping();

// Queue workers started by the scheduler, so shared hosting needs only ONE cron line:
//   * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
// Each worker exits when its queues are empty; the next minute starts it again.
// Setup/sync jobs get their own worker so they never wait behind a long backup.
Schedule::command('queue:work --queue=maintenance --stop-when-empty --sleep=3')
    ->everyMinute()->withoutOverlapping(30)->runInBackground();
Schedule::command('queue:work --queue=backups-high,backups-default --stop-when-empty --sleep=3')
    ->everyMinute()->withoutOverlapping(370)->runInBackground();
