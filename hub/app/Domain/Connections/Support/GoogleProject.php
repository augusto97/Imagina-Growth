<?php

declare(strict_types=1);

namespace App\Domain\Connections\Support;

/**
 * El proyecto de Google Cloud de la app de Google de la plataforma (0.81.0). Su número es el comienzo del ID de cliente
 * (`123456789012-abc.apps.googleusercontent.com`): con él, los enlaces de las guías y de los errores abren la consola ya en
 * ese proyecto, sin que la persona tenga que buscarlo.
 */
final class GoogleProject
{
    /** null si todavía no hay app o su ID no trae el número. */
    public static function number(): ?string
    {
        $id = trim((string) config('igr-connections.google.client_id'));

        return preg_match('/^(\d{6,20})-[a-z0-9]+\.apps\.googleusercontent\.com$/', $id, $m) === 1 ? $m[1] : null;
    }
}
