<?php

use App\Domain\Billing\Http\ConsumptionController;
use App\Domain\Billing\Http\SavingsController;
use Illuminate\Support\Facades\Route;

// «Consumo» (0.40.0): IA, mensajes y llamadas del mes.
Route::get('consumption', [ConsumptionController::class, 'show'])->middleware('throttle:60,1');

// «Cómo pagar menos» (0.94.0): los consejos con lo que pasó en el negocio y el botón de cada uno.
Route::get('consumption/savings', [SavingsController::class, 'show'])->middleware('throttle:60,1');
Route::post('consumption/savings/{tip}', [SavingsController::class, 'use'])->middleware('throttle:20,1');
