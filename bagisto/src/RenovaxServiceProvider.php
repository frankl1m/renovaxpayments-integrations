<?php

namespace Renovax\Bagisto;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class RenovaxServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/payment-methods.php', 'payment_methods');
        $this->mergeConfigFrom(__DIR__.'/system.php', 'core');
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/lang', 'renovax');

        Route::middleware(['web', 'cart.buy_now'])->prefix('renovax')->group(function () {
            Route::get('redirect', [CheckoutController::class, 'redirect'])->name('renovax.redirect');
            Route::get('return/{order}/{key}', [CheckoutController::class, 'return'])->name('renovax.return');
        });
        // No "web" group: the notification has no session or CSRF token, its signature is the permission.
        Route::post('renovax/webhook', WebhookController::class)->name('renovax.webhook');

        Event::listen('sales.refund.save.after', [RefundListener::class, 'handle']);
    }
}
