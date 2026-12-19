<?php

namespace App\Jobs;

use App\Models\RestoreRequest;
use App\Services\Restore\SafeRestoreService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ExecuteRestoreJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 43000;

    public function __construct(
        public readonly string $restoreRequestId
    ) {
        $this->onQueue('backups-high');
    }

    public function handle(SafeRestoreService $safeRestoreService): void
    {
        $restoreRequest = RestoreRequest::find($this->restoreRequestId);
        if (! $restoreRequest) {
            return;
        }

        $safeRestoreService->execute($restoreRequest);
    }
}
