<?php

use App\Domain\Messaging\Push\Http\PushSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * «En tu web» → «Avisos del navegador» (0.57.0, modulos.md M07): los ajustes y las cifras de los avisos a compradores.
 */
Route::get('onsite/push', [PushSettingsController::class, 'show']);
Route::put('onsite/push', [PushSettingsController::class, 'update']);
