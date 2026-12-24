<?php

use App\Domain\Measurement\Http\Controllers\ChatConversionsController;
use App\Domain\Measurement\Http\Controllers\DestinationController;
use App\Domain\Measurement\Http\Controllers\LinkedInRulesController;
use App\Domain\Measurement\Http\Controllers\MeasurementReportController;
use Illuminate\Support\Facades\Route;

/*
 * Medición (M06): destinos de conversiones, entregas, calidad de la señal y gasto.
 * Se incluye dentro de /api/w/{workspace} (ver routes/api.php).
 */
Route::prefix('measurement')->group(function (): void {
    Route::get('destinations', [DestinationController::class, 'index']);
    Route::post('destinations', [DestinationController::class, 'store']);
    Route::patch('destinations/{destination}', [DestinationController::class, 'update']);
    Route::delete('destinations/{destination}', [DestinationController::class, 'destroy']);
    Route::post('destinations/{destination}/test', [DestinationController::class, 'test']);
    // LinkedIn (0.66.0): las reglas de conversión de la cuenta y «Crear» la de un evento.
    Route::get('destinations/{destination}/linkedin-rules', [LinkedInRulesController::class, 'index'])->middleware('throttle:30,1');
    Route::post('destinations/{destination}/linkedin-rules', [LinkedInRulesController::class, 'store'])->middleware('throttle:10,1');
    // Los avisos a Meta de los chats de anuncios de WhatsApp (0.75.0).
    Route::get('whatsapp-ads', [ChatConversionsController::class, 'show']);
    Route::put('whatsapp-ads', [ChatConversionsController::class, 'update']);
    Route::get('deliveries', [MeasurementReportController::class, 'deliveries']);
    Route::get('quality', [MeasurementReportController::class, 'quality']);
    Route::get('spend', [MeasurementReportController::class, 'spend']);
    Route::get('ad-chats', [MeasurementReportController::class, 'adChats']);
    Route::get('ad-visits', [MeasurementReportController::class, 'adVisits']);
});
