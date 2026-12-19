<?php

namespace Tests\Unit;

use App\Services\Backup\ResticProcessRunner;
use Tests\TestCase;

/**
 * Backups must leave the CloudLinux LVE of the SSH login (10 MB/s) but stay polite:
 * idle priority plus our own disk-read cap, with a plain nice/ionice fallback.
 */
class PoliteHeavyCommandTest extends TestCase
{
    public function test_backup_runs_as_capped_idle_systemd_unit_with_fallback(): void
    {
        config(['backupserver.backup_io_read_limit' => '60M', 'backupserver.backup_cpu_quota' => '400']);

        $sh = ResticProcessRunner::politeHeavyCommand('restic backup /home/site --json', '/home/site');

        $this->assertStringContainsString('systemd-run --quiet --wait --pipe --collect', $sh);
        $this->assertStringContainsString('IOSchedulingClass=idle', $sh);
        $this->assertStringContainsString('Nice=19', $sh);
        $this->assertStringContainsString('IOReadBandwidthMax=$BG_IOPATH $BG_LIMIT', $sh);
        $this->assertStringContainsString('CPUQuota=${BG_CPU}%', $sh);
        $this->assertStringContainsString('rm -f -- "$0"', $sh, 'secrets file deletes itself');
        $this->assertStringContainsString('nice -n 19 ionice -c 3 /bin/bash -c "$BG_CMD"', $sh, 'fallback without systemd');
    }
}
