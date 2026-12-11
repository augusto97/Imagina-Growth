<?php

use App\Domain\Consent\Http\ConsentReachController;
use App\Domain\Consent\Http\ConsentTextsController;
use App\Domain\Consent\Http\SendingRulesController;
use Illuminate\Support\Facades\Route;

Route::get('consent/texts', [ConsentTextsController::class, 'index']);
Route::post('consent/texts', [ConsentTextsController::class, 'store']);
Route::put('consent/mode', [ConsentTextsController::class, 'mode']);
Route::put('consent/early-capture', [ConsentTextsController::class, 'earlyCapture']);

// Reglas de envío a la vista y ajustables (0.34.0, M10).
Route::get('consent/sending-rules', [SendingRulesController::class, 'show']);
Route::put('consent/sending-rules', [SendingRulesController::class, 'update']);

// «Cuántos te dejan escribirles» (0.34.0, M11).
Route::get('consent/reach', [ConsentReachController::class, 'show']);
