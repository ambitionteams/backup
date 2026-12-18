<?php

use App\Http\Middleware\AccountScopeMiddleware;
use App\Http\Middleware\EnforceAdminIpWhitelist;
use App\Http\Middleware\EnforceWhmServerIp;
use App\Http\Middleware\SecurityHeadersMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(SecurityHeadersMiddleware::class);

        $middleware->alias([
            'admin.ip' => EnforceAdminIpWhitelist::class,
            'whm.ip' => EnforceWhmServerIp::class,
            'account.scope' => AccountScopeMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
