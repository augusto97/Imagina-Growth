<?php

use App\Domain\Commerce\Http\OrderActionController;
use App\Domain\Inbox\Http\ChatLeadController;
use App\Domain\Inbox\Http\ChatPaymentController;
use App\Domain\Inbox\Http\InboxLaterController;
use Illuminate\Support\Facades\Route;

/*
 * Herramientas del chat (0.32.0, revisión de módulos C4, C7 y C10): «Confirmar pago», «Recuérdame» y «Enviar más tarde»,
 * y la bienvenida y la ausencia sin IA; «Agregar al embudo» (0.41.0); pedidos desde el chat (0.48.0). Dentro de /api/w/{workspace} (routes/api.php).
 */

$cnv = 'cnv_[0-9A-Z]{26}';
Route::post('inbox/conversations/{conversation}/confirm-payment', [ChatPaymentController::class, 'confirm'])->where('conversation', $cnv)->middleware('throttle:20,1');

// «Recuérdame» y «Enviar más tarde» (C7).
$irm = 'irm_[0-9A-Z]{26}';
$ism = 'ism_[0-9A-Z]{26}';
Route::get('inbox/conversations/{conversation}/later', [InboxLaterController::class, 'show'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/reminders', [InboxLaterController::class, 'remind'])->where('conversation', $cnv)->middleware('throttle:30,1');
Route::delete('inbox/conversations/{conversation}/reminders/{reminder}', [InboxLaterController::class, 'forget'])->where(['conversation' => $cnv, 'reminder' => $irm]);
Route::post('inbox/conversations/{conversation}/scheduled', [InboxLaterController::class, 'schedule'])->where('conversation', $cnv)->middleware('throttle:30,1');
Route::patch('inbox/conversations/{conversation}/scheduled/{scheduled}', [InboxLaterController::class, 'edit'])->where(['conversation' => $cnv, 'scheduled' => $ism])->middleware('throttle:30,1');
Route::delete('inbox/conversations/{conversation}/scheduled/{scheduled}', [InboxLaterController::class, 'cancel'])->where(['conversation' => $cnv, 'scheduled' => $ism]);
Route::post('inbox/conversations/{conversation}/scheduled/{scheduled}/send-now', [InboxLaterController::class, 'sendNow'])->where(['conversation' => $cnv, 'scheduled' => $ism])->middleware('throttle:30,1');

// «Agregar al embudo» desde el chat (0.41.0, modulos.md M18).
Route::post('inbox/conversations/{conversation}/lead', [ChatLeadController::class, 'store'])->where('conversation', $cnv)->middleware('throttle:30,1');

// Pedidos desde el chat (0.48.0): el cliente confirma con un botón y la tienda lo hace.
$oac = 'oac_[0-9A-Z]{26}';
Route::post('inbox/conversations/{conversation}/order-actions', [OrderActionController::class, 'store'])->where('conversation', $cnv)->middleware('throttle:20,1');
Route::delete('inbox/conversations/{conversation}/order-actions/{action}', [OrderActionController::class, 'withdraw'])->where(['conversation' => $cnv, 'action' => $oac]);
Route::get('inbox/orders', [OrderActionController::class, 'settings']);
Route::put('inbox/orders', [OrderActionController::class, 'save']);
