<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Mcp;

/** Lo que una app dice que sabe hacer. `complete` es false si había más de lo que leemos: de lo que no se leyó no se sabe nada. */
final class ToolList
{
    /** @param  list<array<string, mixed>>  $tools  tal cual las manda la app, sin repetir nombre */
    public function __construct(public readonly array $tools, public readonly bool $complete) {}
}
