<?php

declare(strict_types=1);

namespace App\Domain\Api\Support;

use App\Domain\Api\Actions\IssueApiToken;
use App\Domain\Api\Models\ApiClient;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TwoFactorRequirement;
use App\Http\Middleware\ResolveWorkspace;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Registrar;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use LogicException;

/**
 * Los tokens OAuth del servidor MCP (0.34.0, A14; docs/api-publica.md §11). Claude se conecta como conector
 * personalizado: la persona entra, elige el negocio y aprueba; el hub (Laravel Passport) entrega un token atado a esa
 * persona y a ese negocio. Aquí se valida el token y se vuelve al mismo `ApiClient` (tipo `mcp`) que usa el token
 * `igr_…`, con los alcances que hoy le da su rol.
 */
final class McpOAuthTokens
{
    /**
     * @return array{client: ApiClient, workspace: Workspace}|array{error: array{0: int, 1: string, 2: string}}
     */
    public static function resolve(string $bearer): array
    {
        try {
            $validated = app(ResourceServer::class)->validateAuthenticatedRequest(
                new ServerRequest('POST', '/api/mcp', ['Authorization' => 'Bearer '.$bearer])
            );
        } catch (OAuthServerException) {
            return ['error' => [401, 'unauthenticated', ApiError::defaultMessage(401)]];
        } catch (LogicException $e) {
            // Sin las llaves de OAuth (igr:mcp:keys): no hay cómo validar; se avisa en los registros y se responde 401.
            report($e);

            return ['error' => [401, 'unauthenticated', ApiError::defaultMessage(401)]];
        }
        $scopes = $validated->getAttribute('oauth_scopes');
        if (! is_array($scopes) || ! in_array(Registrar::OAUTH_SCOPE, $scopes, true)) {
            return ['error' => [403, 'forbidden', __('Este token no tiene el alcance «mcp».')]];
        }
        $userId = (string) $validated->getAttribute('oauth_user_id');
        $oauthClientId = (string) $validated->getAttribute('oauth_client_id');

        $client = self::binding($oauthClientId, $userId);
        $workspace = $client !== null ? Workspace::query()->find($client->workspace_id) : null;
        $user = $userId !== '' ? User::query()->find($userId) : null;
        if ($client === null || $workspace === null || $user === null) {
            return ['error' => [401, 'token_revoked', __('Esta conexión fue desconectada. Vuelve a conectarla desde Claude o ChatGPT.')]];
        }
        // La conexión es de una persona: si ya no es parte del negocio, deja de servir. Tampoco sirve por una entrada de
        // soporte de la plataforma (0.67.0, D6): esa entrada vence y una conexión no debe durar más que ella.
        [$role, , $via] = ResolveWorkspace::membership($user, $workspace);
        if ($role === null || $via === 'platform') {
            return ['error' => [401, 'token_revoked', __('Ya no eres parte de este negocio. Vuelve a conectar y elige otro.')]];
        }
        // 0.67.0 (D7.4): la misma regla de la 2FA que en el panel; si el negocio la exige y la persona no la tiene, no entra.
        if (TwoFactorRequirement::missing($user, $role)) {
            return ['error' => [403, 'two_factor_required', __('Activa la verificación en dos pasos en tu cuenta para usar esta conexión con el negocio.')]];
        }
        $allowed = McpOAuthScopes::forRole($role);
        if ($allowed === []) {
            return ['error' => [403, 'forbidden', __('Tu rol en este negocio no permite usar el servidor MCP.')]];
        }
        // Solo en memoria: lo aprobado, recortado a lo que el rol permite hoy.
        $client->setAttribute('scopes', array_values(array_intersect((array) $client->scopes, $allowed)));

        return ['client' => $client, 'workspace' => $workspace];
    }

    /** La conexión activa de una persona con un cliente OAuth (una por persona y cliente). */
    public static function binding(string $oauthClientId, string $userId): ?ApiClient
    {
        if ($oauthClientId === '' || $userId === '') {
            return null;
        }

        return ApiClient::withoutWorkspaceScope()
            ->where('oauth_client_id', $oauthClientId)->where('user_id', $userId)->whereNull('revoked_at')
            ->latest('created_at')->first();
    }

    /**
     * Desconecta todas las aplicaciones que una persona conectó con OAuth (0.67.0, auditoría de seguridad A19): al
     * restablecer o cambiar la contraseña y al cerrar las demás sesiones, un Claude que conectó quien robó la cuenta deja
     * de servir. Cada conexión queda revocada en su negocio (como «Desconectar» en API e integraciones) y, además, cualquier
     * token, token de renovación o código de esa persona. Devuelve cuántas conexiones cerró. Los tokens `igr_…` de un
     * negocio no son de una persona y siguen (son las integraciones de la tienda).
     */
    public static function revokeAllFor(User $user): int
    {
        $issue = app(IssueApiToken::class);
        $bindings = ApiClient::withoutWorkspaceScope()->where('user_id', $user->id)->whereNotNull('oauth_client_id')->whereNull('revoked_at')->get();
        foreach ($bindings as $binding) {
            $issue->revoke($binding);
        }
        $ids = DB::table('oauth_access_tokens')->where('user_id', $user->id)->where('revoked', false)->pluck('id');
        DB::table('oauth_access_tokens')->whereIn('id', $ids)->update(['revoked' => true]);
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $ids)->update(['revoked' => true]);
        DB::table('oauth_auth_codes')->where('user_id', $user->id)->update(['revoked' => true]);

        return $bindings->count();
    }

    /** Revoca los tokens, los de renovación y los códigos de una persona con un cliente OAuth. */
    public static function revoke(string $oauthClientId, string $userId): void
    {
        $ids = DB::table('oauth_access_tokens')->where('client_id', $oauthClientId)->where('user_id', $userId)->pluck('id');
        DB::table('oauth_access_tokens')->whereIn('id', $ids)->update(['revoked' => true]);
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $ids)->update(['revoked' => true]);
        DB::table('oauth_auth_codes')->where('client_id', $oauthClientId)->where('user_id', $userId)->update(['revoked' => true]);
    }
}
