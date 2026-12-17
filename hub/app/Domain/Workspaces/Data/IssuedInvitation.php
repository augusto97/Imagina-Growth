<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Data;

use App\Domain\Workspaces\Models\Invitation;
use App\Support\Registration;

/**
 * Invitación recién emitida con su enlace en claro. El token solo existe aquí (en la base queda su hash): sirve para
 * mostrar «copiar enlace» a quien invitó, por si el correo no llega o la plataforma aún no tiene correo configurado.
 */
final class IssuedInvitation
{
    public function __construct(public readonly Invitation $invitation, public readonly string $url) {}

    /** **El** enlace de una invitación (`/invitacion/{token}`): el que se copia en «Equipo». */
    public static function urlFor(string $token): string
    {
        return rtrim((string) config('igr.urls.app'), '/').'/invitacion/'.$token;
    }

    /**
     * El enlace del correo (0.67.0, A1): el mismo más la prueba del buzón (`?v=`), que solo conoce quien recibe el correo.
     * Quien se registra con él queda con el correo verificado.
     */
    public static function mailUrlFor(string $token): string
    {
        return self::urlFor($token).'?v='.Registration::mailboxProof($token);
    }
}
