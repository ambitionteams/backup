<?php

namespace App\Console\Commands;

use App\Jobs\VerifySnapshotIntegrityJob;
use App\Models\BackupSnapshot;
use Illuminate\Console\Command;

class VerifyIntegrityCommand extends Command
{
    protected $signature = 'backup:verify-integrity {--days=7 : Verify snapshots within the last N days}';

    protected $description = 'Verify cryptographic Restic/Borg checksums across recent backup snapshots.';

    public function handle(): int
    {
        $days = (int) $this->option('days');

        $snapshots = BackupSnapshot::query()
            ->where('status', 'verified')
            ->where('snapshot_time', '>=', now()->subDays($days))
            ->orderByDesc('snapshot_time')
            ->get()
            ->unique('cpanel_account_id');

        foreach ($snapshots as $snapshot) {
            VerifySnapshotIntegrityJob::dispatch($snapshot->id);
        }

        $this->info("Dispatched integrity verification for {$snapshots->count()} snapshot(s).");

        return self::SUCCESS;
    }
}
