<?php

namespace Renovax\Aimeos;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class RenovaxServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // No "web" group: the notification has no session or CSRF token, its signature is the permission.
        Route::post('renovax/webhook', WebhookController::class)->name('renovax.webhook');
    }
}
