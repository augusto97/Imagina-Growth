<?php

use App\Domain\Payments\Http\PaymentAccountController;
use App\Domain\Payments\Http\PaymentLinkController;
use Illuminate\Support\Facades\Route;

/*
 * Cobros sin WooCommerce (0.51.0, modulos.md M11 y M18): las cuentas de Mercado Pago y Wompi (Conexiones → Cobros) y los
 * enlaces de pago o anticipo desde el chat y el lead. Dentro de /api/w/{workspace} (routes/api.php). Los avisos de las
 * pasarelas están en routes/public/payments.php.
 */

Route::get('payments/accounts', [PaymentAccountController::class, 'index']);
Route::post('payments/accounts', [PaymentAccountController::class, 'store'])->middleware('throttle:10,1');
Route::patch('payments/accounts/{account}', [PaymentAccountController::class, 'update'])->where('account', 'pya_[0-9A-Z]{26}');
Route::delete('payments/accounts/{account}', [PaymentAccountController::class, 'destroy'])->where('account', 'pya_[0-9A-Z]{26}');

Route::post('inbox/conversations/{conversation}/payment-links', [PaymentLinkController::class, 'fromChat'])->where('conversation', 'cnv_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::post('leads/{lead}/payment-links', [PaymentLinkController::class, 'fromLead'])->where('lead', 'ld_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::post('payments/links/{link}/cancel', [PaymentLinkController::class, 'cancel'])->where('link', 'pyl_[0-9A-Z]{26}')->middleware('throttle:30,1');
