<?php

use App\Domain\Billing\Http\Public\BillingWebhookController;
use App\Domain\Billing\Http\Public\InvoicePayController;
use Illuminate\Support\Facades\Route;

/*
 * Cobros de la plataforma (0.74.0): los avisos de Mercado Pago y PayPal y la página para pagar una factura con su enlace
 * firmado. Sin sesión ni CSRF.
 */
Route::post('webhooks/cobros/{provider}', BillingWebhookController::class)->where('provider', 'mercadopago|paypal');
Route::get('pagar/{invoice}/{signature}', [InvoicePayController::class, 'show'])
    ->where('invoice', 'inv_[0-9A-Z]{26}')->where('signature', '[0-9a-f]{32}')->middleware('throttle:60,1');
Route::post('pagar/{invoice}/{signature}/{provider}', [InvoicePayController::class, 'pay'])
    ->where('invoice', 'inv_[0-9A-Z]{26}')->where('signature', '[0-9a-f]{32}')->where('provider', 'mercadopago|paypal')->middleware('throttle:12,1');
