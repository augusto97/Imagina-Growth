<?php

declare(strict_types=1);

use App\Domain\Platform\Legal\Http\LegalPageController;
use App\Domain\Platform\Legal\Http\MetaDataDeletionController;
use App\Support\Http\WebhookGuard;
use Illuminate\Support\Facades\Route;

/*
 * Páginas legales de la plataforma (0.42.0, docs/guias-conexiones.md §5): las direcciones que piden Meta (privacidad,
 * términos y borrado de datos) y Google (privacidad y términos) al publicar la app. Sin sesión ni CSRF. La devolución de
 * llamada de borrado de Meta viene firmada con el secreto de la app (`signed_request`).
 */
Route::get('legal/privacidad', [LegalPageController::class, 'privacy'])->middleware('throttle:120,1');
Route::get('legal/terminos', [LegalPageController::class, 'terms'])->middleware('throttle:120,1');
Route::get('legal/borrado-de-datos', [LegalPageController::class, 'deletion'])->middleware('throttle:60,1');
Route::post('legal/meta/borrado', MetaDataDeletionController::class)->middleware('throttle:'.WebhookGuard::VERIFY);
