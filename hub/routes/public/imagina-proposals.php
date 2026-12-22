<?php

use App\Domain\ImaginaProposals\Http\Public\ProposalWebhookController;
use Illuminate\Support\Facades\Route;

/*
 * 0.80.0: avisos de Imagina Proposals (vieron, firmaron o pagaron una propuesta). Sin sesión ni CSRF: los protege la firma
 * de Proposals con el secreto de la conexión.
 */

Route::post('webhooks/imagina-proposals/{connection}', ProposalWebhookController::class)
    ->where('connection', 'prc_[0-9A-Z]{26}'); // topes después de la firma (0.67.0, WebhookGuard)
