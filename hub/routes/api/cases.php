<?php

use App\Domain\Cases\Http\Panel\CaseController;
use App\Domain\Cases\Http\Panel\CaseStepController;
use Illuminate\Support\Facades\Route;

/*
 * Los casos en el panel (0.91.0, docs/diseno/casos-pqr-ayuda.md §2). `cases-form.php` va antes: por eso `cases/{case}` exige la forma `case_…`.
 */
Route::get('cases', [CaseController::class, 'index'])->middleware('throttle:240,1,cases');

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
        Route::post('resolve', [CaseStepController::class, 'resolve']);
        Route::post('reopen', [CaseStepController::class, 'reopen']);
        Route::post('cancel', [CaseStepController::class, 'cancel']);
    });
});
