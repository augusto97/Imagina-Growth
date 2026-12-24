<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Mcp;

use Laravel\Mcp\Client\Contracts\Method;
use Laravel\Mcp\Client\Protocol;

/**
 * Una página de `tools/list`. La de la librería bota la lista entera por una herramienta mal hecha y escribe su nombre en los registros.
 *
 * @implements Method<array<string, mixed>>
 */
final class ListToolsPage implements Method
{
    public function __construct(private readonly ?string $cursor) {}

    public function method(): string
    {
        return 'tools/list';
    }

    public function params(): array
    {
        return $this->cursor === null ? [] : ['cursor' => $this->cursor];
    }

    /** @return array<string, mixed> */
    public function handle(Protocol $protocol): array
    {
        return $protocol->dispatch($this);
    }
}
