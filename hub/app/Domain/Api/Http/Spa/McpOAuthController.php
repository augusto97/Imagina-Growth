<?php

declare(strict_types=1);

namespace App\Domain\Api\Http\Spa;

use App\Domain\Api\Actions\ConnectMcpOAuth;
use App\Domain\Api\Http\McpAuthorizationController;
use App\Domain\Api\Support\McpOAuthScopes;
use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Passport\Bridge\Client as BridgeClient;
use Laravel\Passport\Bridge\Scope as BridgeScope;
use Laravel\Passport\Bridge\User as BridgeUser;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;

/**
 * La pantalla para conectar Claude con OAuth (`/conectar-mcp`, 0.34.0, A14; docs/api-publica.md §11). El GET de
 * /oauth/authorize deja la solicitud en la sesión; aquí la SPA la lee, la persona elige el negocio y aprueba (o
 * cancela) y el navegador vuelve a Claude con el código.
 */
final class McpOAuthController
{
    /** GET /api/mcp/oauth/request — qué cliente pide conectarse, o a dónde volver después de entrar. */
    public function show(Request $request): JsonResponse
    {
        $resume = $request->session()->pull(McpAuthorizationController::RESUME_KEY);
        if (is_string($resume) && str_starts_with($resume, '/oauth/authorize?')) {
            return new JsonResponse(['resume_url' => $resume]);
        }
        $token = $request->session()->get('authToken');
        $authRequest = self::pending($request);
        if (! is_string($token) || $authRequest === null) {
            return new JsonResponse(['error' => 'not_found', 'message' => __('No hay una conexión pendiente. Vuelve a empezar desde Claude.')], 404);
        }
        $redirect = $authRequest->getRedirectUri() ?? (array) $authRequest->getClient()->getRedirectUri();

        return new JsonResponse([
            'client' => ['name' => $authRequest->getClient()->getName()],
            'redirect_host' => (string) parse_url(is_array($redirect) ? (string) ($redirect[0] ?? '') : $redirect, PHP_URL_HOST),
            'auth_token' => $token,
        ]);
    }

    /** POST /api/w/{ws}/mcp/oauth/approve — conecta en este negocio y devuelve la URL de vuelta con el código. */
    public function approve(Request $request, CurrentWorkspace $current, Entitlements $entitlements, ConnectMcpOAuth $connect, AuthorizationServer $server): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $request->validate(['auth_token' => ['required', 'string', 'max:100']]);
        $workspace = $current->get();
        /** @var User $actor */
        $actor = $request->user();
        // 0.67.0 (D6): desde el soporte de la plataforma no se conecta Claude a un negocio ajeno.
        PlatformSupport::denyNewAccess($actor, $workspace);
        $role = $current->role();
        if (! $entitlements->allows($workspace, 'mcp')) {
            return new JsonResponse(['error' => 'plan_required', 'message' => __('El plan de este negocio no incluye el servidor MCP.')], 402);
        }
        $authRequest = self::pull($request);
        if ($authRequest === null) {
            return new JsonResponse(['error' => 'expired', 'message' => __('La solicitud venció. Vuelve a conectar desde Claude.')], 422);
        }
        $scopes = $role !== null ? McpOAuthScopes::forRole($role) : [];
        if ($scopes === []) {
            abort(403);
        }
        /** @var User $user */
        $user = $request->user();
        $connect->handle($workspace, $user, $authRequest->getClient()->getIdentifier(), $authRequest->getClient()->getName(), $scopes);
        $authRequest->setAuthorizationApproved(true);

        return new JsonResponse(['redirect_url' => $server->completeAuthorizationRequest($authRequest, new PsrResponse)->getHeaderLine('Location')]);
    }

    /** POST /api/mcp/oauth/deny — vuelve a Claude con `error=access_denied`. */
    public function deny(Request $request, AuthorizationServer $server): JsonResponse
    {
        $request->validate(['auth_token' => ['required', 'string', 'max:100']]);
        $authRequest = self::pull($request);
        if ($authRequest === null) {
            return new JsonResponse(['error' => 'expired', 'message' => __('La solicitud venció. Vuelve a conectar desde Claude.')], 422);
        }
        $authRequest->setAuthorizationApproved(false);
        try {
            $location = $server->completeAuthorizationRequest($authRequest, new PsrResponse)->getHeaderLine('Location');
        } catch (OAuthServerException $e) {
            $location = $e->generateHttpResponse(new PsrResponse)->getHeaderLine('Location');
        }

        return new JsonResponse(['redirect_url' => $location]);
    }

    /** La solicitud en la sesión, si es de quien está conectado (sin sacarla). */
    private static function pending(Request $request): ?AuthorizationRequestInterface
    {
        $serialized = $request->session()->get('authRequest');
        if (! is_string($serialized)) {
            return null;
        }
        $authRequest = unserialize($serialized, ['allowed_classes' => [AuthorizationRequest::class, BridgeClient::class, BridgeScope::class, BridgeUser::class]]);
        $user = $request->user();
        if (! $authRequest instanceof AuthorizationRequestInterface || $user === null || $authRequest->getUser()?->getIdentifier() !== (string) $user->getAuthIdentifier()) {
            return null;
        }

        return $authRequest;
    }

    /** Saca la solicitud de la sesión si el `auth_token` coincide (un solo uso). */
    private static function pull(Request $request): ?AuthorizationRequestInterface
    {
        $authRequest = self::pending($request);
        $token = $request->session()->pull('authToken');
        $request->session()->forget('authRequest');

        return is_string($token) && hash_equals($token, (string) $request->input('auth_token')) ? $authRequest : null;
    }
}
