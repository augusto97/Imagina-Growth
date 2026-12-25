<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed;

use RuntimeException;

/**
 * Por qué no se pudo usar el archivo de productos de una tienda (0.95.0). El mensaje es una clave: el texto para la persona, con qué hacer, lo arma
 * `FeedProblemText`. Nunca lleva la dirección del archivo, que puede traer una clave.
 */
final class FeedProblem extends RuntimeException
{
    /** @param  array<string, int|string|null>  $params  lo que hace falta para explicarlo: en qué renglón, qué columna, qué firewall */
    public function __construct(public readonly string $reason, public readonly array $params = [])
    {
        parent::__construct($reason);
    }
}
