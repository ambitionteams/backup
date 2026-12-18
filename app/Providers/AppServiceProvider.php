<?php

namespace App\Providers;

use App\Models\BackupSnapshot;
use App\Models\RestoreRequest;
use App\Policies\RestoreRequestPolicy;
use App\Policies\SnapshotPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Gate::policy(BackupSnapshot::class, SnapshotPolicy::class);
        Gate::policy(RestoreRequest::class, RestoreRequestPolicy::class);
    }
}
