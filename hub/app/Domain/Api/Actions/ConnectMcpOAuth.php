<?php

declare(strict_types=1);

namespace App\Domain\Api\Actions;

use App\Domain\Api\Models\ApiClient;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * Deja conectado a Claude (u otro cliente MCP con OAuth) en el negocio que eligió la persona (0.34.0, A14). La conexión
 * es un `ApiClient` de tipo `mcp` atado a la persona y al cliente OAuth: hay una sola por persona y cliente, así que
 * aprobar otro negocio desconecta el anterior y sus tokens.
 */
final class ConnectMcpOAuth
{
    public function __construct(private readonly RecordAuditLog $audit, private readonly IssueApiToken $tokens) {}

    /** @param  list<string>  $scopes */
    public function handle(Workspace $workspace, User $user, string $oauthClientId, string $name, array $scopes): ApiClient
    {
        $previous = ApiClient::withoutWorkspaceScope()->where('oauth_client_id', $oauthClientId)->where('user_id', $user->id)->whereNull('revoked_at')->get();
        foreach ($previous as $old) {
            if ($old->workspace_id === $workspace->id) {
                $old->forceFill(['scopes' => $scopes, 'name' => mb_substr($name, 0, 120)])->save();

                return $old;
            }
            $this->tokens->revoke($old);
        }
        if (ApiClient::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNull('revoked_at')->count() >= IssueApiToken::MAX_ACTIVE) {
            throw ValidationException::withMessages(['auth_token' => __('Este negocio llegó al máximo de :max conexiones activas. Revoca alguna en API e integraciones.', ['max' => IssueApiToken::MAX_ACTIVE])]);
        }
        $client = ApiClient::query()->create([
            'workspace_id' => $workspace->id, 'name' => mb_substr($name, 0, 120), 'kind' => 'mcp', 'scopes' => $scopes,
            'created_by' => $user->id, 'user_id' => $user->id, 'oauth_client_id' => $oauthClientId,
        ]);
        $this->audit->handle('mcp.oauth_connected', $client, ['name' => $client->name, 'scopes' => $scopes], $workspace->id);

        return $client;
    }
}
