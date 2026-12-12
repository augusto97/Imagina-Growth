<?php

declare(strict_types=1);

namespace App\Domain\Api\Http;

use App\Domain\Api\Support\McpOAuthTokens;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Scope;

/**
 * GET /oauth/authorize del servidor MCP (0.34.0, A14; docs/api-publica.md §11). Es el de Laravel Passport con dos
 * cambios: quien no ha entrado va a /login y vuelve aquí solo, y la pantalla para aprobar es la de la SPA
 * (`/conectar-mcp`), donde la persona elige el negocio. Solo se salta esa pantalla si la persona ya tiene una conexión
 * activa con ese cliente (Claude renovando su sesión).
 */
final class McpAuthorizationController extends AuthorizationController
{
    public const RESUME_KEY = 'mcp_oauth_resume';

    protected function promptForLogin(Request $request): never
    {
        $request->session()->put('promptedForLogin', true);
        $request->session()->put(self::RESUME_KEY, $request->getRequestUri());

        throw new HttpResponseException(redirect()->to('/login?next='.rawurlencode('/conectar-mcp')));
    }

    /** @param  Scope[]  $scopes */
    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return McpOAuthTokens::binding((string) $client->getKey(), (string) $user->getAuthIdentifier()) !== null
            && parent::hasGrantedScopes($user, $client, $scopes);
    }
}
