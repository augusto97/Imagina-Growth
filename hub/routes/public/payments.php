<?php

use App\Domain\Payments\Http\Public\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

/*
 * Cobros (0.51.0): los avisos de pago de Mercado Pago y Wompi para cada cuenta. Sin sesión ni CSRF: el pago se consulta
 * otra vez con la llave del negocio antes de contar (PaymentWebhookController).
 */
Route::post('webhooks/pagos/{provider}/{account}', PaymentWebhookController::class)
    ->where('provider', 'mercadopago|wompi')->where('account', 'pya_[0-9A-Z]{26}')->middleware('throttle:120,1');
