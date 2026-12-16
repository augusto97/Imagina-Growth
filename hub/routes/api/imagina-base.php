<?php

use App\Domain\ImaginaBase\Http\BaseSyncController;
use Illuminate\Support\Facades\Route;

/*
 * Imagina Base (0.64.0, modulos.md M19): conectar con la llave, elegir la lista de cada fuente y emparejar sus campos.
 * Dentro de /api/w/{workspace} (routes/api.php). Permiso `manageApi` en el controlador.
 */

$ibaseSource = 'contacts|leads|orders';

Route::get('integrations/imagina-base', [BaseSyncController::class, 'show']);
Route::post('integrations/imagina-base/connection', [BaseSyncController::class, 'connect'])->middleware('throttle:10,1');
Route::delete('integrations/imagina-base/connection', [BaseSyncController::class, 'disconnect']);
Route::post('integrations/imagina-base/connection/webhook', [BaseSyncController::class, 'webhook'])->middleware('throttle:10,1');
Route::get('integrations/imagina-base/lists', [BaseSyncController::class, 'lists'])->middleware('throttle:60,1');
Route::get('integrations/imagina-base/lists/{list}/fields', [BaseSyncController::class, 'fields'])->whereNumber('list')->middleware('throttle:60,1');
Route::put('integrations/imagina-base/syncs/{source}', [BaseSyncController::class, 'save'])->where('source', $ibaseSource)->middleware('throttle:20,1');
Route::patch('integrations/imagina-base/syncs/{source}', [BaseSyncController::class, 'toggle'])->where('source', $ibaseSource);
Route::delete('integrations/imagina-base/syncs/{source}', [BaseSyncController::class, 'destroy'])->where('source', $ibaseSource);
Route::post('integrations/imagina-base/syncs/{source}/retry', [BaseSyncController::class, 'retry'])->where('source', $ibaseSource)->middleware('throttle:20,1');
Route::post('integrations/imagina-base/syncs/{source}/run', [BaseSyncController::class, 'run'])->where('source', $ibaseSource)->middleware('throttle:20,1');
