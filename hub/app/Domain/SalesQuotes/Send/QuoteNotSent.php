<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Send;

use RuntimeException;

/**
 * La cotización no salió (0.92.0): sigue como estaba y el mensaje dice por qué y qué hacer. `way`: el camino que se eligió ya no se puede, y el panel
 * muestra los de ahora; `not_sent`: el canal no la recibió.
 */
final class QuoteNotSent extends RuntimeException
{
    /** @param 'way'|'not_sent' $reason */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
