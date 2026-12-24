<?php

use App\Domain\Cases\Http\Panel\CaseController;
use App\Domain\Cases\Http\Panel\CaseEvidenceController;
use App\Domain\Cases\Http\Panel\CaseNewController;
use App\Domain\Cases\Http\Panel\CaseSettingsController;
use App\Domain\Cases\Http\Panel\CaseStepController;
use Illuminate\Support\Facades\Route;

/*
 * Los casos en el panel (0.91.0, docs/diseno/casos-pqr-ayuda.md §2). `cases-form.php` va antes: por eso `cases/{case}` exige la forma `case_…`.
 */
Route::middleware('throttle:240,1,cases')->group(function (): void {
    Route::get('cases', [CaseController::class, 'index']);
    Route::get('cases/for', [CaseNewController::class, 'of']);
    Route::get('cases/settings', [CaseSettingsController::class, 'show']);
    Route::patch('cases/settings', [CaseSettingsController::class, 'update']);
    Route::get('cases/new', [CaseNewController::class, 'show']);
    Route::get('cases/new/dates', [CaseNewController::class, 'dates']);
});
Route::middleware('throttle:30,1,cases-new')->group(function (): void {
    Route::post('cases', [CaseNewController::class, 'store']);
    Route::post('cases/new/ai', [CaseNewController::class, 'ai']);
});

// La evidencia: armarla cuesta más que verla.
Route::middleware('throttle:20,1,cases-get')->group(function (): void {
    Route::get('cases/export', [CaseEvidenceController::class, 'sheet']);
    Route::get('cases/{case}/pdf', [CaseEvidenceController::class, 'pdf'])->where('case', 'case_[0-9A-Z]{26}');
});

Route::prefix('cases/{case}')->where(['case' => 'case_[0-9A-Z]{26}', 'file' => 'cfi_[0-9A-Z]{26}'])->group(function (): void {
    Route::middleware('throttle:240,1,cases')->group(function (): void {
        Route::get('/', [CaseController::class, 'show']);
        Route::get('files/{file}', [CaseController::class, 'file']);
        Route::post('seen', [CaseStepController::class, 'seen']);
    });
    Route::middleware('throttle:60,1,cases-do')->group(function (): void {
        Route::patch('/', [CaseStepController::class, 'edit']);
        Route::post('note', [CaseStepController::class, 'note']);
        Route::post('tell', [CaseStepController::class, 'tell']);
        Route::post('assign', [CaseStepController::class, 'assign']);
        Route::post('review', [CaseStepController::class, 'review']);
        Route::post('wait', [CaseStepController::class, 'wait']);
        Route::post('step', [CaseStepController::class, 'check']);
        Route::post('extend', [CaseStepController::class, 'extend']);
        Route::post('answer', [CaseStepController::class, 'draft']);
        Route::post('resolve', [CaseStepController::class, 'resolve']);
        Route::post('reopen', [CaseStepController::class, 'reopen']);
        Route::post('cancel', [CaseStepController::class, 'cancel']);
    });
});
