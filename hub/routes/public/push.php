<?php

use App\Domain\Messaging\Push\Http\PushPublicController;
use Illuminate\Support\Facades\Route;

/*
 * Avisos del navegador a compradores (0.57.0, api-connector.md §8.3): suscribirse desde la tienda y darse de baja
 * desde el aviso. Sin sesión ni CSRF; el preflight CORS de /p/{key}/* lo atiende routes/ingest.php. El tope por IP
 * (con hash) va en el controlador.
 */
Route::post('p/{publicKey}/push/subscribe', [PushPublicController::class, 'subscribe'])->where('publicKey', 'pk_[0-9a-z]{32}');
Route::post('p/{publicKey}/push/off', [PushPublicController::class, 'off'])->where('publicKey', 'pk_[0-9a-z]{32}');
