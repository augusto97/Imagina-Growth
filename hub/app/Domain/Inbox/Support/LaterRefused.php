<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use RuntimeException;

/**
 * «Recuérdame» o «Enviar más tarde» que no se puede (0.32.0, C7), con el motivo en palabras: `when` (la hora no sirve),
 * `window` (a esa hora la ventana de 24 h estará cerrada; `offerTemplate` dice si se puede programar una plantilla),
 * `limit` (demasiados en el chat), `invalid` (falta el texto, la plantilla o el archivo) o `gone` (ya salió o se canceló).
 */
final class LaterRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 422, public readonly bool $offerTemplate = false)
    {
        parent::__construct($message);
    }
}
