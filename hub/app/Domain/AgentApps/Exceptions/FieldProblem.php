<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Exceptions;

use RuntimeException;

/** Un dato que falta o no vale (`ToolFields::values`). `label`: dónde está, en palabras («Cliente → Correo»). */
final class FieldProblem extends RuntimeException
{
    public function __construct(public readonly string $field, public readonly string $label, public readonly bool $missing)
    {
        parent::__construct('agent_app_field');
    }
}
