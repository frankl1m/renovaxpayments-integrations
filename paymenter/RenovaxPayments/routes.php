<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\RenovaxPayments\RenovaxPayments;

Route::post('/extensions/renovaxpayments/webhook', [RenovaxPayments::class, 'webhook'])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->name('extensions.gateways.renovaxpayments.webhook');
