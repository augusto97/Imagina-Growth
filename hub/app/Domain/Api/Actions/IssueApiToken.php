<?php

declare(strict_types=1);

namespace App\Domain\Api\Actions;

use App\Domain\Api\Models\ApiClient;
use App\Domain\Api\Support\McpOAuthTokens;
use App\Domain\Api\Support\Scopes;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Crea un cliente de la API con su token. El token (`igr_…`) se devuelve una sola vez;
 * el hub guarda solo su hash (Sanctum) y los primeros caracteres para reconocerlo.
 */
final class IssueApiToken
{
    public const MAX_ACTIVE = 50;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  list<string>  $scopes
     * @return array{0: ApiClient, 1: string}
     */
    public function handle(string $workspaceId, string $name, string $kind, array $scopes, ?string $userId, ?string $preset = null, ?CarbonImmutable $expiresAt = null): array
    {
        $scopes = Scopes::clean($kind === 'mcp' ? [...$scopes, 'mcp'] : $scopes);
        $client = ApiClient::query()->create([
            'workspace_id' => $workspaceId, 'name' => mb_substr($name, 0, 120), 'kind' => $kind, 'preset' => $preset,
            'scopes' => $scopes, 'created_by' => $userId,
        ]);
        $plain = 'igr_'.$client->createToken($kind.':'.$client->id, $scopes, $expiresAt)->plainTextToken;
        $client->forceFill(['token_prefix' => mb_substr($plain, 0, 12)])->save();
        $this->audit->handle('api_token.created', $client, ['name' => $client->name, 'kind' => $kind, 'scopes' => $scopes, 'preset' => $preset], $workspaceId);

        return [$client, $plain];
    }

    /**
     * Cambia el nombre, los permisos y el vencimiento sin cambiar el token (0.81.0): lo que ya está conectado sigue igual.
     * El vencimiento vive en el token de Sanctum. Uno del servidor MCP conserva su alcance `mcp`.
     *
     * @param  list<string>  $scopes
     */
    public function update(ApiClient $client, string $name, array $scopes, ?CarbonImmutable $expiresAt): void
    {
        $scopes = Scopes::clean($client->kind === 'mcp' ? [...$scopes, 'mcp'] : $scopes);
        $before = ['name' => $client->name, 'scopes' => array_values((array) $client->scopes), 'expires_at' => self::day($client->expiresAt())];
        DB::transaction(function () use ($client, $name, $scopes, $expiresAt): void {
            $client->forceFill(['name' => mb_substr($name, 0, 120), 'scopes' => $scopes])->save();
            foreach ($client->tokens()->get() as $token) {
                $token->forceFill(['abilities' => $scopes, 'expires_at' => $expiresAt])->save();
            }
        });
        $client->unsetRelation('tokens');
        $this->audit->handle('api_token.updated', $client, [
            'before' => $before, 'after' => ['name' => $client->name, 'scopes' => $scopes, 'expires_at' => self::day($expiresAt)],
        ], $client->workspace_id);
    }

    private static function day(?DateTimeInterface $at): ?string
    {
        return $at?->format('Y-m-d');
    }

    public function revoke(ApiClient $client): void
    {
        if ($client->revoked_at !== null) {
            return;
        }
        $client->forceFill(['revoked_at' => now()])->save();
        $client->tokens()->delete();
        // Conectado con OAuth (Claude): sus tokens y los de renovación dejan de servir al instante.
        if ($client->oauth_client_id !== null && $client->user_id !== null) {
            McpOAuthTokens::revoke($client->oauth_client_id, $client->user_id);
        }
        $this->audit->handle('api_token.revoked', $client, ['name' => $client->name], $client->workspace_id);
    }
}
