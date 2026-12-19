<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The nightly backup starts at 02:00 India time (20:30 UTC), not 02:00 UTC (07:30 IST). */
class BackupScheduleTimeTest extends TestCase
{
    public function test_nightly_backup_runs_at_2am_india_time(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'backup:dispatch-scheduled'));

        $this->assertNotNull($event);
        $this->assertSame('Asia/Kolkata', $event->timezone);

        Carbon::setTestNow(Carbon::parse('2026-12-19 20:30:00', 'UTC'));
        $this->assertTrue($event->isDue($this->app), 'due at 20:30 UTC = 02:00 IST');

        Carbon::setTestNow(Carbon::parse('2026-12-20 02:00:00', 'UTC'));
        $this->assertFalse($event->isDue($this->app), 'no longer at 02:00 UTC = 07:30 IST');

        Carbon::setTestNow();
    }
}
