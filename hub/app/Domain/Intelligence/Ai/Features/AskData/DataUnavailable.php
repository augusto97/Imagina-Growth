<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\AskData;

use RuntimeException;

/**
 * La base no respondió al correr la consulta (0.84.0): no es culpa de la pregunta y se puede repetir en un momento. Su
 * mensaje es lo que lee la IA, sin el error técnico (la consulta, la dirección de la base).
 */
final class DataUnavailable extends RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Los datos no respondieron esta vez. La consulta está bien: no la cambies ni la repitas; dile a la persona que vuelva a intentarlo en un momento.', 0, $previous);
    }
}
