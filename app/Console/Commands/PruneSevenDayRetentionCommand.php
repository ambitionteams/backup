<?php

namespace App\Console\Commands;

use App\Jobs\PruneRetentionJob;
use App\Models\CpanelAccount;
use Illuminate\Console\Command;

class PruneSevenDayRetentionCommand extends Command
{
    protected $signature = 'backup:prune-7day-retention';

    protected $description = 'Enforce strict 7-day rolling snapshot retention with zero-data-loss verification guard.';

    public function handle(): int
    {
        $accounts = CpanelAccount::withTrashed()->get();

        foreach ($accounts as $account) {
            PruneRetentionJob::dispatch($account->id);
        }

        $this->info("Dispatched 7-day retention pruning for {$accounts->count()} cPanel account(s).");

        return self::SUCCESS;
    }
}
