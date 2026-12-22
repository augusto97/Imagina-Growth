<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Events;

use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Foundation\Events\Dispatchable;

/** El negocio cambió de moneda en Configuración (`PATCH /api/w/{ws}`, 0.76.0): Comercio rehace sus montos en segundo plano. */
final class WorkspaceCurrencyChanged
{
    use Dispatchable;

    public function __construct(public readonly Workspace $workspace) {}
}
