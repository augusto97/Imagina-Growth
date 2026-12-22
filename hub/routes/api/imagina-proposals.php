<?php

use App\Domain\ImaginaProposals\Http\ProposalConnectionController;
use Illuminate\Support\Facades\Route;

/*
 * Imagina Proposals (0.80.0, modulos.md M19): la dirección para sus avisos y a qué etapa pasa el lead. Dentro de
 * /api/w/{workspace} (routes/api.php). Permiso `manageApi` en el controlador.
 */

Route::get('integrations/imagina-proposals', [ProposalConnectionController::class, 'show']);
Route::post('integrations/imagina-proposals', [ProposalConnectionController::class, 'store'])->middleware('throttle:10,1');
Route::put('integrations/imagina-proposals', [ProposalConnectionController::class, 'update'])->middleware('throttle:20,1');
Route::delete('integrations/imagina-proposals', [ProposalConnectionController::class, 'destroy']);
