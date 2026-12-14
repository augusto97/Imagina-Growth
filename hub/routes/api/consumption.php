<?php

use App\Domain\Billing\Http\ConsumptionController;
use Illuminate\Support\Facades\Route;

// «Consumo» (0.40.0): IA, mensajes y llamadas del mes.
Route::get('consumption', [ConsumptionController::class, 'show'])->middleware('throttle:60,1');
