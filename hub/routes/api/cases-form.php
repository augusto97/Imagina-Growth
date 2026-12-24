<?php

use App\Domain\Cases\Http\Panel\CaseFormSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * El formulario público de peticiones, quejas y reclamos, en el panel (0.91.0, docs/diseno/casos-pqr-ayuda.md §5). Los demás ajustes de los
 * casos van aparte.
 */
Route::get('cases/form', [CaseFormSettingsController::class, 'show']);
Route::patch('cases/form', [CaseFormSettingsController::class, 'update']);
Route::post('cases/form/preview', [CaseFormSettingsController::class, 'preview']);
Route::post('cases/form/template', [CaseFormSettingsController::class, 'template']);
