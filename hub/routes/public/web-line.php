<?php

use App\Domain\Sites\Http\Public\WebLineController;
use App\Domain\Sites\Web\WebBundles;
use Illuminate\Support\Facades\Route;

/*
 * La línea de código para una web sin nuestro plugin (0.95.0, docs/api-connector.md §8.5) y los archivos que carga. Van bajo `/p` para que también
 * salgan del dominio de la agencia; los atienden las réplicas de ingesta (`@ingest` del Caddyfile).
 */

Route::get('p/js/{version}/{file}', [WebLineController::class, 'bundle'])->where(['version' => '[a-f0-9]{12}', 'file' => WebBundles::FILE]);
Route::get('p/{publicKey}/web.js', [WebLineController::class, 'line']);
