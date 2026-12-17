<?php

use App\Domain\Payments\Http\Public\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

/*
 * Cobros (0.51.0): los avisos de pago de Mercado Pago y Wompi para cada cuenta. Sin sesión ni CSRF: el pago se consulta
 * otra vez con la llave del negocio antes de contar (PaymentWebhookController). Los topes van en el controlador, después
 * de revisar la firma (0.67.0, WebhookGuard).
 */
Route::post('webhooks/pagos/{provider}/{account}', PaymentWebhookController::class)
    ->where('provider', 'mercadopago|wompi')->where('account', 'pya_[0-9A-Z]{26}');
