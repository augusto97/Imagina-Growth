<?php

use App\Domain\Api\Http\McpAuthorizationController;
use App\Domain\Api\Http\Middleware\AuthenticateApiClient;
use App\Domain\Api\Http\Middleware\ThrottleApiClient;
use App\Domain\Mcp\GrowthServer;
use App\Providers\SecurityAuthServiceProvider;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Controllers\AccessTokenController;

/*
 * Servidor MCP de Imagina Growth (M19, docs/api-publica.md §11). Transporte HTTP
 * («streamable HTTP») en /api/mcp con un token del espacio de trabajo con alcance
 * `mcp` (Authorization: Bearer igr_…) o con OAuth 2.1 (0.34.0, A14): Claude se agrega como conector personalizado con
 * la URL, la persona entra, elige el negocio y aprueba en /conectar-mcp. El plan debe incluir el módulo `mcp`.
 *
 * OAuth con Laravel Passport (sus rutas propias apagadas en el ModuleServiceProvider de Api): /oauth/authorize (la de
 * Passport, con el ingreso y la pantalla de la SPA), /oauth/token, el registro dinámico de clientes (/oauth/register)
 * y los metadatos en /.well-known (laravel/mcp).
 */

Route::get('oauth/authorize', [McpAuthorizationController::class, 'authorize'])
    ->middleware(['web', 'throttle:60,1'])
    ->name('passport.authorizations.authorize');
Route::post('oauth/token', [AccessTokenController::class, 'issueToken'])
    ->middleware('throttle:60,1')
    ->name('passport.token');
// 0.67.0 (B23): con nombre propio (un contador aparte del resto) y con tope diario para el registro dinámico de clientes.
Route::middleware('throttle:'.SecurityAuthServiceProvider::OAUTH_PUBLIC)->group(fn () => Mcp::oauthRoutes());

// 0.67.0 (A14): el tope de tokens malos por red va antes de autenticar (los tokens que sirven no cuentan).
Mcp::web('/api/mcp', GrowthServer::class)
    ->middleware(['throttle:'.SecurityAuthServiceProvider::API_UNAUTHENTICATED, AuthenticateApiClient::class.':mcp', ThrottleApiClient::class])
    ->name('mcp.growth');
