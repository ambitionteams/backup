<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('backup:health-check')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('backup:sync-accounts')->everySixHours()->withoutOverlapping();
Schedule::command('backup:dispatch-scheduled')->dailyAt('02:00')->withoutOverlapping();
Schedule::command('backup:prune-7day-retention')->dailyAt('04:30')->withoutOverlapping();
Schedule::command('backup:verify-integrity')->dailyAt('05:30')->withoutOverlapping();
