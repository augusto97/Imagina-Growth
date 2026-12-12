<?php

use App\Domain\Api\Http\EcosystemOAuthController;
use Illuminate\Support\Facades\Route;

/*
 * Conectar los productos de Imagina sin copiar el token (0.34.0, A14; docs/api-publica.md §8.1): el hub es el servidor
 * de autorización de OAuth 2.1 de sus productos (clientes públicos con PKCE S256). Sin sesión ni CSRF: la persona
 * aprueba en la SPA (`/conectar-producto`, con su sesión) y el producto canjea el código aquí.
 */
Route::get('oauth/ecosystem/authorize', [EcosystemOAuthController::class, 'authorize'])->middleware('throttle:60,1')->name('ecosystem.authorize');
Route::post('oauth/ecosystem/token', [EcosystemOAuthController::class, 'token'])->middleware('throttle:30,1')->name('ecosystem.token');
