<?php

use App\Domain\Inbox\Says\Http\SaysController;
use Illuminate\Support\Facades\Route;

/*
 * «Si el cliente dice…» (0.93.0, docs/diseno/reglas-y-ritmo.md §3). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('says', [SaysController::class, 'index']);
Route::post('says/trials', [SaysController::class, 'try'])->middleware('throttle:20,1,igr-says-trial');
Route::get('says/trials/{trial}', [SaysController::class, 'trial'])->where('trial', '[0-9a-z]{26}');
