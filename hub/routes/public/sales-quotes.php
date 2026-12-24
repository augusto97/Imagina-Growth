<?php

use App\Domain\SalesQuotes\Http\Public\QuotePageController;
use App\Domain\SalesQuotes\Support\QuoteLink;
use Illuminate\Support\Facades\Route;

/*
 * La cotización que ve el cliente (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): `/p/{clave}/cotizacion/{token}`. Sin sesión ni CSRF: la
 * protege su enlace firmado (`QuoteLink`), que no se escribe en los registros del servidor. Límites por IP (con hash) en el controlador.
 */
Route::prefix('p/{publicKey}/cotizacion/{token}')->where(['token' => QuoteLink::PATTERN])->controller(QuotePageController::class)->group(function (): void {
    Route::get('', 'show');
    Route::get('total', 'total');
    Route::get('estado', 'state');
    Route::post('abierta', 'opened');
    Route::post('aceptar', 'accept');
    Route::post('codigo', 'code');
    Route::post('pagar', 'pay');
    Route::post('pregunta', 'ask');
    Route::post('ahora-no', 'decline');
    Route::post('actualizar', 'renew');
});
