<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Support;

use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;

/**
 * La cuenta de Google de donde salen las hojas de un espacio de trabajo: una sola, aparte de la de anuncios y de los calendarios
 * (`oauth_connections.subject = sheets`). Su permiso, `drive.file`, solo abre las hojas que creó la app o que la persona eligió.
 */
final class SheetsConnection
{
    public const SUBJECT = 'sheets';

    public const LABEL = 'Google Sheets';

    public const SCOPE = 'https://www.googleapis.com/auth/drive.file';

    /** La conexión, aunque ya no sirva, o null si nunca se conectó (o se desconectó). */
    public static function of(string $workspaceId): ?OAuthConnection
    {
        return OAuthConnection::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('provider', ConnectionProvider::Google->value)
            ->where('subject', self::SUBJECT)->where('status', '!=', OAuthConnection::REVOKED)->first();
    }

    /** La que sirve ahora: activa y con el permiso de las hojas. */
    public static function usable(string $workspaceId): ?OAuthConnection
    {
        $connection = self::of($workspaceId);

        return $connection !== null && $connection->isActive() && $connection->hasScope(self::SCOPE) ? $connection : null;
    }
}
