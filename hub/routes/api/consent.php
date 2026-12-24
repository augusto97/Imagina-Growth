<?php

use App\Domain\Consent\Http\ConsentReachController;
use App\Domain\Consent\Http\ConsentTextsController;
use App\Domain\Consent\Http\CookieBannersController;
use App\Domain\Consent\Http\SendingRulesController;
use Illuminate\Support\Facades\Route;

Route::get('consent/texts', [ConsentTextsController::class, 'index']);
Route::post('consent/texts', [ConsentTextsController::class, 'store']);
Route::put('consent/mode', [ConsentTextsController::class, 'mode']);
Route::put('consent/early-capture', [ConsentTextsController::class, 'earlyCapture']);

// Reglas de envío a la vista y ajustables (0.34.0, M10).
Route::get('consent/sending-rules', [SendingRulesController::class, 'show']);
Route::put('consent/sending-rules', [SendingRulesController::class, 'update']);

// Qué aviso de cookies tiene cada sitio y cuánto se mide (0.84.0, S20).
Route::get('consent/banners', [CookieBannersController::class, 'show']);
// Nuestro aviso en una web con la línea de código (0.95.0); en WordPress se enciende en el plugin.
Route::put('consent/banners/{site}', [CookieBannersController::class, 'update']);

// «Cuántos te dejan escribirles» (0.34.0, M11).
Route::get('consent/reach', [ConsentReachController::class, 'show']);
