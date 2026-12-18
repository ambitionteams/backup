<?php

use Illuminate\Support\Str;

return [
    'domain' => env('HORIZON_DOMAIN'),
    'path' => env('HORIZON_PATH', 'horizon'),
    'use' => 'default',
    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),
    'middleware' => ['web', 'auth', 'admin.ip'],
    'waits' => [
        'redis:backups-high' => 30,
        'redis:backups-default' => 120,
        'redis:maintenance' => 300,
    ],
    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],
    'silenced' => [],
    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],
    'fast_termination' => false,
    'memory_limit' => 256,

    'defaults' => [
        'supervisor-high' => [
            'connection' => 'redis',
            'queue' => ['backups-high'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 6,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 3,
            'timeout' => 1800,
            'nice' => 0,
        ],
        'supervisor-default' => [
            'connection' => 'redis',
            'queue' => ['backups-default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 8,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 3,
            'timeout' => 3600,
            'nice' => 10,
        ],
        'supervisor-maintenance' => [
            'connection' => 'redis',
            'queue' => ['maintenance'],
            'balance' => 'simple',
            'maxProcesses' => 2,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 2,
            'timeout' => 3600,
            'nice' => 15,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-high' => ['maxProcesses' => 6],
            'supervisor-default' => ['maxProcesses' => 10],
            'supervisor-maintenance' => ['maxProcesses' => 2],
        ],
        'local' => [
            'supervisor-high' => ['maxProcesses' => 2],
            'supervisor-default' => ['maxProcesses' => 2],
            'supervisor-maintenance' => ['maxProcesses' => 1],
        ],
    ],
];
