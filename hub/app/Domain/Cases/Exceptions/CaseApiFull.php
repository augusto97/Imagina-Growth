<?php

declare(strict_types=1);

namespace App\Domain\Cases\Exceptions;

use RuntimeException;

/** Otro sistema ya abrió hoy todos los casos que se pueden, de esa persona o del negocio (0.94.0). */
final class CaseApiFull extends RuntimeException
{
    /** @param int $seconds lo que falta para que quepa otro */
    public function __construct(public readonly int $seconds)
    {
        parent::__construct('too many cases');
    }
}
