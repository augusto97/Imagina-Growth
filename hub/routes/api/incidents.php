<?php

use App\Domain\Inbox\Incidents\Http\IncidentController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentMomentController;
use Illuminate\Support\Facades\Route;

/*
 * «Muchos escriben por lo mismo» y «Aviso del momento» (0.93.0, docs/diseno/reglas-y-ritmo.md §4). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('inbox/incidents', [IncidentController::class, 'index']);
Route::put('inbox/incidents', [IncidentController::class, 'update']);
Route::get('inbox/incidents/{incident}', [IncidentController::class, 'show'])->where('incident', 'inc_[0-9A-Za-z]+');
Route::post('inbox/incidents/{incident}/known', [IncidentController::class, 'known'])->where('incident', 'inc_[0-9A-Za-z]+');

Route::get('agent/moments', [AgentMomentController::class, 'index']);
Route::post('agent/moments', [AgentMomentController::class, 'store'])->middleware('throttle:30,1,igr-agent-moments');
Route::patch('agent/moments/{moment}', [AgentMomentController::class, 'update'])->where('moment', 'amo_[0-9A-Za-z]+');
Route::delete('agent/moments/{moment}', [AgentMomentController::class, 'destroy'])->where('moment', 'amo_[0-9A-Za-z]+');
