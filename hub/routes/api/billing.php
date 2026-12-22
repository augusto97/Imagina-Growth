<?php

use App\Domain\Billing\Http\BillingController;
use App\Domain\Billing\Http\SubscriptionController;
use Illuminate\Support\Facades\Route;

// Plan y facturación del espacio de trabajo (M21).
Route::get('billing', [BillingController::class, 'show']);
Route::post('billing/usage/refresh', [BillingController::class, 'refresh'])->middleware('throttle:10,1');
Route::post('billing/plan-request', [BillingController::class, 'requestPlan'])->middleware('throttle:5,1');
Route::get('billing/invoices/{invoice}/pdf', [BillingController::class, 'pdf']);
// El cobro automático con Mercado Pago o PayPal (0.74.0): cuánto cobraría, activarlo, volver de la pasarela y cancelarlo.
Route::post('billing/subscription/quote', [SubscriptionController::class, 'quote'])->middleware('throttle:30,1');
Route::post('billing/subscription', [SubscriptionController::class, 'store'])->middleware('throttle:6,1');
Route::post('billing/subscription/refresh', [SubscriptionController::class, 'refresh'])->middleware('throttle:20,1');
Route::post('billing/subscription/cancel', [SubscriptionController::class, 'cancel'])->middleware('throttle:6,1');
