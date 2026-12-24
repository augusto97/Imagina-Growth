<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use RuntimeException;

/** Lo suyo y lo nuevo, sumados, dejan algo que no se puede publicar (0.94.0). Deshace lo que se alcanzó a poner. */
final class MergeBreaks extends RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('La suma no se puede publicar.');
    }
}
