<?php

declare(strict_types=1);

namespace App\Domain\Api\Support;

use App\Domain\Api\Models\ApiClient;
use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Del token Bearer al cliente y su espacio de trabajo, para la API pública y el
 * servidor MCP (también el token OAuth de Claude, solo en el MCP). Devuelve el error (código, mensaje, estado) si no
 * se puede usar.
 */
final class ClientResolver
{
    public function __construct(private readonly Entitlements $entitlements) {}

    /**
     * @param  'api'|'mcp'  $module
     * @return array{client: ApiClient, workspace: Workspace}|array{error: array{0: int, 1: string, 2: string}}
     */
    public function resolve(?string $bearer, string $module): array
    {
        if ($bearer === null || $bearer === '') {
            return ['error' => [401, 'unauthenticated', ApiError::defaultMessage(401)]];
        }
        $token = null;
        if (str_starts_with($bearer, 'igr_')) {
            $found = $this->fromWorkspaceToken(substr($bearer, 4));
            $token = $found['token'] ?? null;
        } elseif ($module === 'mcp') {
            // Claude conectado con OAuth (0.34.0, A14): el token es de una persona en un negocio.
            $found = McpOAuthTokens::resolve($bearer);
        } else {
            return ['error' => [401, 'unauthenticated', ApiError::defaultMessage(401)]];
        }
        if (isset($found['error'])) {
            return ['error' => $found['error']];
        }
        [$client, $workspace] = [$found['client'], $found['workspace']];
        // «Cerrar este negocio» (0.34.0, A14): la API y el MCP de un negocio cerrado no responden.
        if (WorkspaceClosure::isClosed($workspace)) {
            return ['error' => [403, 'workspace_closed', __('Este negocio está cerrado.')]];
        }
        if ($module === 'mcp' && ! $client->can('mcp')) {
            return ['error' => [403, 'forbidden', __('Este token no tiene el alcance «mcp».')]];
        }
        if (! $this->entitlements->allows($workspace, $module)) {
            return ['error' => [402, 'plan_required', $module === 'mcp' ? __('Tu plan no incluye el servidor MCP.') : ApiError::defaultMessage(402)]];
        }
        // Último uso: como mucho una escritura por minuto y token.
        if (Cache::add('api:last_used:'.$client->id, 1, 60)) {
            ApiClient::withoutWorkspaceScope()->whereKey($client->id)->update(['last_used_at' => now()]);
            $token?->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return ['client' => $client, 'workspace' => $workspace];
    }

    /**
     * El token `igr_…` (Sanctum) del espacio de trabajo.
     *
     * @return array{client: ApiClient, workspace: Workspace, token: PersonalAccessToken}|array{error: array{0: int, 1: string, 2: string}}
     */
    private function fromWorkspaceToken(string $plain): array
    {
        $token = PersonalAccessToken::findToken($plain);
        if ($token === null || $token->tokenable_type !== ApiClient::class) {
            return ['error' => [401, 'unauthenticated', ApiError::defaultMessage(401)]];
        }
        /** @var ApiClient|null $client */
        $client = ApiClient::withoutWorkspaceScope()->find($token->tokenable_id);
        $workspace = $client !== null ? Workspace::query()->find($client->workspace_id) : null;
        if ($client === null || $workspace === null || $client->isRevoked()) {
            return ['error' => [401, 'token_revoked', __('Este token fue revocado.')]];
        }
        // 0.81.0: dice por qué, para que quien lo integró sepa que basta con cambiarle la fecha en el panel.
        if ($token->expires_at !== null && $token->expires_at->isPast()) {
            return ['error' => [401, 'token_expired', __('Este token venció. Cámbiale la fecha en API e integraciones → Tokens o crea otro.')]];
        }

        return ['client' => $client, 'workspace' => $workspace, 'token' => $token];
    }

    public function perMinute(Workspace $workspace): int
    {
        return max(1, $this->entitlements->limit($workspace, 'api_requests_per_minute') ?? (int) config('igr.api.per_minute', 120));
    }
}
