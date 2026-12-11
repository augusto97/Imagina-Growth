<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use RuntimeException;

/**
 * La carga reanudable de Meta no salió (`MetaResumableUpload`). `reason`: `no_app` (la plataforma no tiene el ID de la
 * app de Meta), `meta` (Meta la rechazó; el mensaje es el de Meta) o `connection` (no respondió). Quien la usa dice el
 * motivo en sus palabras.
 */
final class MetaUploadFailed extends RuntimeException
{
    public const NO_APP = 'no_app';

    public const META = 'meta';

    public const CONNECTION = 'connection';

    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message);
    }
}
