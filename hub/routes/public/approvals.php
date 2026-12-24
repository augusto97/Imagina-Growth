<?php

declare(strict_types=1);

use App\Domain\Approvals\Http\Public\ApprovalPageController;
use Illuminate\Support\Facades\Route;

/*
 * El enlace para aprobar una campaña (0.94.0, docs/diseno/para-la-agencia.md §3). Sin sesión ni cookies: la clave del enlace es la prueba, y Caddy
 * la tapa en los registros. Un `GET` nunca responde nada. Sin exigir la forma de la clave: un enlace cortado al copiarlo muestra nuestra página.
 */
Route::prefix('p/{publicKey}/aprobar/{token}')->group(function (): void {
    Route::get('/', [ApprovalPageController::class, 'show']);
    Route::post('/', [ApprovalPageController::class, 'answer']);
    Route::get('correo/{item}/{version}', [ApprovalPageController::class, 'mail'])->where(['item' => 'aqi_[0-9A-Za-z]{26}', 'version' => '[A-Za-z0-9]{1,8}']);
});
