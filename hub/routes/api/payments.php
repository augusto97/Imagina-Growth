<?php

use App\Domain\Payments\Http\ChargesController;
use App\Domain\Payments\Http\LeadPaymentController;
use App\Domain\Payments\Http\PaymentAccountController;
use App\Domain\Payments\Http\PaymentLinkController;
use Illuminate\Support\Facades\Route;

/*
 * Cobros sin WooCommerce (0.51.0, modulos.md M11 y M18): las cuentas de Mercado Pago y Wompi (Conexiones → Cobros) y los
 * enlaces de pago o anticipo desde el chat, el lead y, desde «Cobros», a una persona (0.84.0). Dentro de /api/w/{workspace}
 * (routes/api.php). Los avisos de las pasarelas están en routes/public/payments.php.
 */

Route::get('payments/accounts', [PaymentAccountController::class, 'index']);
Route::post('payments/accounts', [PaymentAccountController::class, 'store'])->middleware('throttle:10,1');
Route::patch('payments/accounts/{account}', [PaymentAccountController::class, 'update'])->where('account', 'pya_[0-9A-Z]{26}');
Route::delete('payments/accounts/{account}', [PaymentAccountController::class, 'destroy'])->where('account', 'pya_[0-9A-Z]{26}');

Route::post('inbox/conversations/{conversation}/payment-links', [PaymentLinkController::class, 'fromChat'])->where('conversation', 'cnv_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::post('leads/{lead}/payment-links', [PaymentLinkController::class, 'fromLead'])->where('lead', 'ld_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::get('contacts/{contact}/payment-links', [PaymentLinkController::class, 'ofContact'])->where('contact', 'ct_[0-9A-Z]{26}');
Route::post('contacts/{contact}/payment-links', [PaymentLinkController::class, 'fromContact'])->where('contact', 'ct_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::post('payments/links/{link}/cancel', [PaymentLinkController::class, 'cancel'])->where('link', 'pyl_[0-9A-Z]{26}')->middleware('throttle:30,1');

// «Anotar un pago» en un lead (0.85.0): lo que pagó por fuera de la plataforma, y deshacerlo si se anotó mal.
Route::post('leads/{lead}/payments', [LeadPaymentController::class, 'store'])->where('lead', 'ld_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::post('payments/links/{link}/undo', [LeadPaymentController::class, 'undo'])->where('link', 'pyl_[0-9A-Z]{26}')->middleware('throttle:30,1');

// «Cobros» (0.81.0): todos los enlaces del negocio, el archivo, «Recordar» y «Ya lo revisé».
Route::get('payments/links', [ChargesController::class, 'index']);
Route::get('payments/links/export', [ChargesController::class, 'export'])->middleware('throttle:10,1');
Route::post('payments/links/{link}/remind', [ChargesController::class, 'remind'])->where('link', 'pyl_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::post('payments/links/{link}/reviewed', [ChargesController::class, 'reviewed'])->where('link', 'pyl_[0-9A-Z]{26}')->middleware('throttle:30,1');
