<?php

declare(strict_types=1);

use App\Domain\Sites\Http\InstallPageController;
use Illuminate\Support\Facades\Route;

/*
 * Los pasos y el código para quien maneja la web de un negocio (0.95.0, docs/diseno/en-cualquier-web.md §2.2). Sin sesión ni cookies. Caddy las manda al
 * panel y tapa la clave en los registros. Sin exigir la forma de la clave: un enlace cortado al copiarlo muestra nuestra página.
 */
Route::get('p/{publicKey}/instalar/{token}', [InstallPageController::class, 'show']);
Route::post('p/{publicKey}/instalar/{token}', [InstallPageController::class, 'check']);
