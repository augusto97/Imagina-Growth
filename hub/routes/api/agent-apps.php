<?php

use App\Domain\AgentApps\Http\AgentAppController;
use Illuminate\Support\Facades\Route;

/*
 * Otras apps conectadas con un enlace para que el agente use lo que saben hacer (0.90.0, docs/diseno/conexiones-abiertas.md §4): la lista la ve
 * quien usa la bandeja (`ws.useInbox`); lo demás, quien administra (`ws.manageWorkspace`). Entrar con la cuenta vuelve a `/oauth/apps/callback`.
 */

$apg = 'apg_[0-9A-Z]{26}';

Route::get('agent/apps', [AgentAppController::class, 'index']);
Route::post('agent/apps', [AgentAppController::class, 'store'])->middleware('throttle:20,1');
Route::post('agent/apps/login', [AgentAppController::class, 'login'])->middleware('throttle:20,1');
Route::get('agent/apps/{app}', [AgentAppController::class, 'show'])->where('app', $apg);
Route::put('agent/apps/{app}', [AgentAppController::class, 'update'])->where('app', $apg)->middleware('throttle:20,1');
Route::delete('agent/apps/{app}', [AgentAppController::class, 'destroy'])->where('app', $apg);
Route::post('agent/apps/{app}/login', [AgentAppController::class, 'relogin'])->where('app', $apg)->middleware('throttle:20,1');
Route::post('agent/apps/{app}/check', [AgentAppController::class, 'check'])->where('app', $apg)->middleware('throttle:20,1');
Route::put('agent/apps/{app}/tools', [AgentAppController::class, 'tool'])->where('app', $apg)->middleware('throttle:120,1');
