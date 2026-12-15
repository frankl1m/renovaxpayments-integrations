<?php

namespace Renovax\Lunar;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Lunar\Facades\Payments;

class RenovaxServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/renovax.php', 'renovax');
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/renovax.php' => config_path('renovax.php')], 'renovax-config');
        $this->loadTranslationsFrom(__DIR__.'/lang', 'renovax');

        // Here and not in register(), where Lunar may not have loaded its own types and statuses yet.
        config([
            'lunar.payments.types.renovax' => config('lunar.payments.types.renovax') ?? ['driver' => 'renovax'],
            'lunar.orders.statuses'        => config('lunar.orders.statuses', []) + [
                config('renovax.review_status') => [
                    'label' => __('renovax::messages.review-status'), 'color' => '#d97706', 'mailers' => [], 'notifications' => [], 'favourite' => true,
                ],
            ],
        ]);
        Payments::extend('renovax', fn ($app) => $app->make(RenovaxPayment::class));

        Route::middleware('web')->prefix('renovax')->group(function () {
            Route::get('pay', [CheckoutController::class, 'pay'])->name('renovax.pay');
            // Not {order}: Lunar turns that name into a model in every route.
            Route::get('return/{id}/{key}', [CheckoutController::class, 'return'])->name('renovax.return');
        });
        // No "web" group: the notification has no session or CSRF token, its signature is the permission.
        Route::post('renovax/webhook', WebhookController::class)->name('renovax.webhook');
    }
}
