<?php

use App\Domain\Sites\Http\WebSiteController;
use Illuminate\Support\Facades\Route;

/*
 * Una web que no es de WordPress, con la línea de código (0.95.0, docs/diseno/en-cualquier-web.md §2). Todo pide `manageSites`; mirar una dirección y
 * comprobar la línea abren páginas de afuera, así que llevan un tope aparte.
 */
Route::post('sites/web/look', [WebSiteController::class, 'look'])->middleware('throttle:20,1');
Route::post('sites/web', [WebSiteController::class, 'store'])->middleware('throttle:20,1');
Route::put('sites/{site}/web', [WebSiteController::class, 'update']);
Route::post('sites/{site}/web/check', [WebSiteController::class, 'check'])->middleware('throttle:30,1');
Route::post('sites/{site}/web/link', [WebSiteController::class, 'createLink'])->middleware('throttle:30,1');
Route::delete('sites/{site}/web/link', [WebSiteController::class, 'revokeLink']);
Route::post('sites/{site}/web/addresses', [WebSiteController::class, 'addAddress'])->middleware('throttle:30,1');
Route::put('sites/{site}/web/addresses/{address}', [WebSiteController::class, 'answerAddress']);
Route::delete('sites/{site}/web/addresses/{address}', [WebSiteController::class, 'removeAddress']);
