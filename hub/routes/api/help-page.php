<?php

use App\Domain\HelpPage\Http\HelpPageController;
use Illuminate\Support\Facades\Route;

/*
 * La página de ayuda del negocio, en el agente (0.91.0, docs/diseno/casos-pqr-ayuda.md §6). Una búsqueda se nombra por la huella de sus palabras.
 */

Route::get('agent/help-page', [HelpPageController::class, 'show']);
Route::put('agent/help-page', [HelpPageController::class, 'update']);
Route::get('agent/help-page/items', [HelpPageController::class, 'items']);
Route::get('agent/help-page/items/{item}', [HelpPageController::class, 'item'])->where('item', '[A-Za-z0-9_:]+');
Route::put('agent/help-page/items', [HelpPageController::class, 'choose'])->middleware('throttle:60,1');
Route::post('agent/help-page/preview', [HelpPageController::class, 'preview'])->middleware('throttle:60,1');
Route::get('agent/help-page/searches', [HelpPageController::class, 'searches']);
Route::post('agent/help-page/searches/{search}/dismiss', [HelpPageController::class, 'dismiss'])->where('search', '[a-f0-9]{40}');
Route::post('agent/help-page/searches/{search}/answer', [HelpPageController::class, 'answer'])->where('search', '[a-f0-9]{40}')->middleware('throttle:60,1');
