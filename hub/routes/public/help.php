<?php

use App\Domain\HelpPage\Http\Public\HelpCenterController;
use Illuminate\Support\Facades\Route;

/*
 * La página de ayuda del negocio (0.91.0, docs/diseno/casos-pqr-ayuda.md §6, api-connector.md §8.3). Sin sesión ni CSRF: la clave es la pública del
 * sitio (pk_…) o el ID público del espacio de trabajo (ws_…). Una dirección mal copiada llega igual: la limpia el controlador.
 */

Route::get('p/{publicKey}/ayuda', [HelpCenterController::class, 'home']);
Route::get('p/{publicKey}/ayuda/tema/{topic}', [HelpCenterController::class, 'topic'])->where('topic', '[^/]{1,120}');
Route::get('p/{publicKey}/ayuda/{slug}', [HelpCenterController::class, 'show'])->where('slug', '[^/]{1,200}');
Route::post('p/{publicKey}/ayuda/{slug}/sirvio', [HelpCenterController::class, 'vote'])->where('slug', '[^/]{1,200}');
