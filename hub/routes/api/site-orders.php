<?php

use App\Domain\Sites\Http\SiteOrderSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * Qué cuenta como venta en cada tienda (0.75.0, eventos.md §5): estados pagados, contraentrega y métodos que se confirman a
 * mano. Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('sites/{site}/order-settings', [SiteOrderSettingsController::class, 'show']);
Route::put('sites/{site}/order-settings', [SiteOrderSettingsController::class, 'update'])->middleware('throttle:30,1');
