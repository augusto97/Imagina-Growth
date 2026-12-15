<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Exceptions;

use RuntimeException;

/**
 * Un formulario que no se pudo mandar (0.52.0), con el motivo en palabras para quien lo pidió y una clave para la SPA:
 * `channel` (no es un número oficial de WhatsApp), `window` (la ventana de 24 h está cerrada), `source` (el servicio, el
 * cotizador o las preguntas ya no están), `slots` (no hay horarios libres), `too_long` (no cabe en una pantalla), `meta`
 * (Meta no lo aceptó) o `send` (el mensaje no salió).
 */
final class ChatFormFailed extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }
}
