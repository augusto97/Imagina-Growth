<?php

use App\Domain\Inbox\Http\ChatPaymentController;
use Illuminate\Support\Facades\Route;

/*
 * Herramientas del chat (0.32.0, revisión de módulos C4, C7 y C10): «Confirmar pago», «Recuérdame» y «Enviar más tarde»,
 * y la bienvenida y la ausencia sin IA. Dentro de /api/w/{workspace} (routes/api.php).
 */

$cnv = 'cnv_[0-9A-Z]{26}';
Route::post('inbox/conversations/{conversation}/confirm-payment', [ChatPaymentController::class, 'confirm'])->where('conversation', $cnv)->middleware('throttle:20,1');
