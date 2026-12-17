<?php

use App\Domain\ImaginaBase\Http\Public\BaseWebhookController;
use Illuminate\Support\Facades\Route;

/*
 * 0.64.0: avisos de Imagina Base (registros creados, cambiados y borrados en las listas sincronizadas). Sin sesión ni
 * CSRF: los protege la firma de Base con el secreto de la conexión (hub/CLAUDE.md §21).
 */

Route::post('webhooks/imagina-base/{connection}', BaseWebhookController::class)
    ->where('connection', 'ibc_[0-9A-Z]{26}'); // topes después de la firma (0.67.0, WebhookGuard)
