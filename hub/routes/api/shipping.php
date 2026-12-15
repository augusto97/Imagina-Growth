<?php

use App\Domain\Commerce\Http\ShippingController;
use Illuminate\Support\Facades\Route;

/*
 * Envíos (0.49.0, modulos.md M09 y M11): los ajustes y las cifras. Dentro de /api/w/{workspace} (routes/api.php). La
 * página pública del envío está en routes/public/shipping.php.
 */

Route::get('shipping', [ShippingController::class, 'show']);
Route::put('shipping/settings', [ShippingController::class, 'save'])->middleware('throttle:30,1');
