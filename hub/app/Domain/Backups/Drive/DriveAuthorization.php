<?php

declare(strict_types=1);

namespace App\Domain\Backups\Drive;

use App\Domain\Connections\Data\TokenSet;
use App\Domain\Connections\Providers\GoogleProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\OAuthStates;
use App\Domain\Workspaces\Models\User;

/**
 * El permiso para guardar las copias de la plataforma en Google Drive (0.80.0, docs/despliegue.md §6.1), con la app de
 * Google de la plataforma y su dirección de vuelta de siempre. Solo pide `drive.file` (los archivos que crea la app) y
 * el correo, para mostrar qué cuenta quedó.
 *
 * El permiso **no** se guarda del lado de la app: viaja en el pedido a root, que lo deja en `/etc/growth` (0600), y
 * desde ahí lo renueva rclone.
 */
final class DriveAuthorization
{
    /** Clave del `state`: lo firma y lo amarra a este flujo (no es de un espacio de trabajo). */
    public const STATE = 'backups_drive';

    private const SCOPE = 'https://www.googleapis.com/auth/drive.file';

    public function __construct(private readonly GoogleProvider $google, private readonly OAuthStates $states) {}

    public function configured(): bool
    {
        return $this->google->missing() === [];
    }

    /** La pantalla de permiso de Google, con un `state` de un solo uso de esa persona y PKCE; `$workspace` es a dónde vuelve. */
    public function url(User $user, ?string $workspace): string
    {
        [$verifier, $challenge] = OAuthStates::pkce();
        $state = $this->states->issue('', (string) $user->getAuthIdentifier(), self::STATE, ['code_verifier' => $verifier, 'workspace' => $workspace]);

        return $this->google->authorizationUrl($state, 'backups', $challenge);
    }

    /**
     * Gasta el `state`; null si no vale para esa persona.
     *
     * @return array{verifier: string, workspace: string|null}|null
     */
    public function consume(string $state, ?User $user): ?array
    {
        $row = $this->states->consume($state, self::STATE, $user !== null ? (string) $user->getAuthIdentifier() : null);
        $verifier = $row['payload']['code_verifier'] ?? null;

        return is_string($verifier) ? ['verifier' => $verifier, 'workspace' => is_string($row['payload']['workspace'] ?? null) ? $row['payload']['workspace'] : null] : null;
    }

    public function exchange(string $code, string $verifier): TokenSet
    {
        $token = $this->google->exchange($code, $verifier);
        // La persona puede desmarcar el permiso de Drive en la pantalla de Google.
        if (! in_array(self::SCOPE, $token->scopes, true)) {
            throw new ConnectionError(__('Falta el permiso de Google Drive. Vuelve a conectar y déjalo marcado.'), 'scopes');
        }

        return $token;
    }

    /**
     * Lo que necesita rclone, para el pedido `connect_drive`.
     *
     * @return array{config: array<string, string|null>, secrets: array<string, string|null>}
     */
    public function request(TokenSet $token): array
    {
        return [
            'config' => ['client_id' => (string) config('igr-connections.google.client_id'), 'account' => $token->accountName],
            'secrets' => [
                'client_secret' => (string) config('igr-connections.google.client_secret'),
                'access_token' => $token->accessToken,
                'refresh_token' => $token->refreshToken,
                'expires_at' => $token->expiresAt?->utc()->format('Y-m-d\TH:i:s\Z'),
            ],
        ];
    }
}
