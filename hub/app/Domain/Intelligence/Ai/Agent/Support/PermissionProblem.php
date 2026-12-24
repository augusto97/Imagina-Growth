<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use RuntimeException;

/** Un permiso que no se puede poner así (0.90.0): `$reason` le dice a la pantalla qué ofrecer y el mensaje, qué falta y dónde. */
final class PermissionProblem extends RuntimeException
{
    /** @param  'alone_needs_ok'|'untested'|'read_only'|'skill'|'setup'|'limit'  $reason */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
