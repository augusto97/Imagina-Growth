<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Exceptions;

use RuntimeException;

/** El agente no puede usar una herramienta (`ToolSchemaReader`). `why`: una de `ToolCatalog::WHY`. */
final class UnusableTool extends RuntimeException
{
    public function __construct(public readonly string $why)
    {
        parent::__construct('agent_app_tool:'.$why);
    }
}
