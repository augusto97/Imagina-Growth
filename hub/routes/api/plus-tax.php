<?php

use App\Domain\Commerce\Http\PlusTaxController;
use Illuminate\Support\Facades\Route;

/* Qué precios muestran «+ IVA» (0.98.0). Dentro de /api/w/{workspace} (routes/api.php). */
Route::prefix('plus-tax')->controller(PlusTaxController::class)->group(function (): void {
    Route::get('', 'show');
    Route::put('', 'update')->middleware('throttle:30,1');
    Route::get('options', 'options')->middleware('throttle:120,1');
});
