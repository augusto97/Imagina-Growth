<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

/**
 * Lo que dijo la comprobación de una firma de un correo (0.96.0, `DkimCheck`).
 */
final readonly class DkimSignature
{
    /**
     * @param  string  $domain  el dominio que firma, en minúsculas
     * @param  string|null  $problem  por qué no vale: `malformed`, `algorithm`, `expired`, `partial`, `body`, `no_key`, `weak_key`, `testing`, `signature`
     * @param  list<string>  $covers  las cabeceras que firma, en minúsculas
     */
    public function __construct(public string $domain, public string $selector, public ?string $problem = null, public array $covers = []) {}

    public function valid(): bool
    {
        return $this->problem === null;
    }
}
