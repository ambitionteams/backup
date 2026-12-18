<?php

use App\Http\Controllers\Api\SsoTokenController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['whm.ip'])->group(function (): void {
    Route::post('/sso/token', [SsoTokenController::class, 'issueToken'])->name('api.v1.sso.token');
    Route::post('/webhooks/whm', [SsoTokenController::class, 'handleWebhook'])->name('api.v1.webhooks.whm');
});
