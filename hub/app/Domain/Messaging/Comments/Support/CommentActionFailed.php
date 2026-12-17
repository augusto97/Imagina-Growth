<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Support;

use RuntimeException;

/**
 * La red no dejó contestar, ocultar o leer un comentario (0.53.0); el mensaje ya va en palabras para la pantalla.
 * `temporary` (0.66.0) dice si vale la pena reintentar (sin red, un límite de llamadas o un error del servidor de la red).
 */
final class CommentActionFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $temporary = false)
    {
        parent::__construct($message);
    }
}
