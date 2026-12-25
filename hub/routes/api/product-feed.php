<?php

use App\Domain\Commerce\Feed\Http\ProductFeedController;
use Illuminate\Support\Facades\Route;

/*
 * Los productos desde el archivo que la tienda ya le manda a Google (0.95.0, docs/diseno/en-cualquier-web.md §4). Lo que abre la tienda tiene su propio
 * tope por web en el controlador.
 */
Route::prefix('sites/{site}/product-feed')->controller(ProductFeedController::class)->group(function () {
    Route::get('/', 'show');
    Route::post('/', 'store')->middleware('throttle:60,1');
    Route::delete('/', 'destroy');
    Route::delete('draft', 'discard');
    Route::put('answers', 'answer')->middleware('throttle:60,1');
    Route::post('use', 'use')->middleware('throttle:60,1');
    Route::post('refresh', 'refresh')->middleware('throttle:60,1');
    Route::post('decide', 'decide')->middleware('throttle:60,1');
    Route::post('undo', 'undo')->middleware('throttle:60,1');
});
