<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\ImaginaWhats;

use Illuminate\Http\Client\Response;

/**
 * El resultado de bajar un archivo de Imagina Whats (`ImaginaWhatsMedia::fetch`): el archivo, `pending` (Imagina Whats
 * aún no lo tiene) o una falla que vale la pena reintentar (`retry`: sin conexión o error del servidor) o no.
 */
final readonly class ImaginaWhatsDownload
{
    private function __construct(public ?Response $response, public bool $pending, public bool $retry) {}

    public static function ok(Response $response): self
    {
        return new self($response, false, false);
    }

    public static function pending(): self
    {
        return new self(null, true, true);
    }

    public static function failed(bool $retry): self
    {
        return new self(null, false, $retry);
    }
}
