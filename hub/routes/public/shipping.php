<?php

use App\Domain\Commerce\Http\Public\ShipmentPageController;
use Illuminate\Support\Facades\Route;

/*
 * Envíos (0.49.0): la página del envío con el enlace firmado. Sin sesión ni CSRF.
 */
Route::get('envio/{token}', ShipmentPageController::class)->where('token', '[A-Za-z0-9._-]{20,400}')->middleware('throttle:60,1');
