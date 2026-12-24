<?php

declare(strict_types=1);

use App\Domain\Cases\Http\Public\CaseFormController;
use App\Domain\Cases\Http\Public\CasePageController;
use App\Domain\Cases\Http\Public\LostCaseController;
use Illuminate\Support\Facades\Route;

/*
 * Lo que ve el cliente de un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §4 y §5): el formulario de peticiones, quejas y reclamos, «perdí mi
 * enlace» y la página de su caso. Sin sesión ni cookies. Caddy ya las manda al panel y tapa la clave del caso en los registros.
 */
Route::prefix('p/{publicKey}')->group(function (): void {
    Route::get('pqr', [CaseFormController::class, 'show']);
    Route::post('pqr', [CaseFormController::class, 'store']);
    Route::post('pqr/archivo', [CaseFormController::class, 'upload']);
    Route::get('pqr/ejemplo', [CaseFormController::class, 'sample']);
    Route::get('pqr/mi-caso', [LostCaseController::class, 'ask']);
    Route::post('pqr/mi-caso', [LostCaseController::class, 'send']);
    // Sin exigir la forma de la clave: un enlace cortado al copiarlo muestra nuestra página, con otra forma de escribirle al negocio.
    Route::prefix('caso/{token}')->group(function (): void {
        Route::get('/', [CasePageController::class, 'show']);
        Route::post('archivo', [CasePageController::class, 'upload']);
        Route::get('archivo/{file}', [CasePageController::class, 'file'])->where('file', 'cfi_[0-9A-Za-z]{26}');
        Route::post('{action}', [CasePageController::class, 'act'])->whereIn('action', array_keys(CasePageController::ACTIONS));
    });
});
