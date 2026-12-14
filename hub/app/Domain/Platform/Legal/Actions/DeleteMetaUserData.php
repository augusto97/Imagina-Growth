<?php

declare(strict_types=1);

namespace App\Domain\Platform\Legal\Actions;

use App\Domain\Connections\Actions\DisconnectConnection;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Platform\Legal\Models\PlatformDeletionRequest;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Lo que se borra cuando una persona quita la app de Meta y pide borrar sus datos: las conexiones que hizo con su cuenta
 * de Facebook (Conexiones con un clic: anuncios, Messenger, Instagram y WhatsApp), en todos los espacios de trabajo.
 * Cada una se desconecta con `DisconnectConnection` (sin llamar a Meta: la persona ya quitó la app) y pierde lo que la
 * ligaba a esa persona (su identificador, su nombre, los permisos y lo que autorizó). Los mensajes de los clientes de
 * cada negocio no son de esa persona: los trata el negocio como responsable (docs/cumplimiento.md §1).
 */
final class DeleteMetaUserData
{
    public function __construct(
        private readonly DisconnectConnection $disconnect,
        private readonly RecordAuditLog $audit,
        private readonly CurrentWorkspace $current,
    ) {}

    public function handle(string $requestId, string $subject): void
    {
        $request = PlatformDeletionRequest::query()->find($requestId);
        if ($request === null || $request->status === PlatformDeletionRequest::COMPLETED) {
            return;
        }

        $count = 0;
        $connections = OAuthConnection::withoutWorkspaceScope()
            ->whereIn('provider', [ConnectionProvider::Meta->value, ConnectionProvider::MetaWhatsApp->value])
            ->where('external_id', $subject)
            ->orderBy('id')->get();
        foreach ($connections as $connection) {
            $workspace = Workspace::query()->find($connection->workspace_id);
            if ($workspace === null) {
                continue;
            }
            $this->current->run($workspace, function () use ($connection, $request): void {
                if ($connection->status !== OAuthConnection::REVOKED) {
                    $this->disconnect->handle($connection, revokeRemote: false);
                }
                $connection->forceFill([
                    'status' => OAuthConnection::REVOKED,
                    'credentials' => null,
                    'external_id' => null,
                    'account_name' => null,
                    'scopes' => null,
                    'assets' => null,
                    'last_error' => null,
                    'revoked_at' => $connection->revoked_at ?? now(),
                ])->save();
                $this->audit->handle('connection.meta_data_deleted', $connection, ['provider' => $connection->provider->value, 'request' => $request->publicId()], $connection->workspace_id);
            });
            $count++;
        }

        $request->forceFill([
            'status' => PlatformDeletionRequest::COMPLETED,
            'connections' => $request->connections + $count,
            'completed_at' => now(),
        ])->save();
    }
}
