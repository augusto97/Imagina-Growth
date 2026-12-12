<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Events;

use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Cambió algo del horario del negocio (0.35.0): el horario de atención (`settings.business_hours`), la zona horaria o el
 * país (sus festivos). Lo escuchan las llamadas de WhatsApp para volver a mandar el horario de llamadas a Meta
 * (`ResyncCallHours`).
 */
final class WorkspaceHoursChanged
{
    use Dispatchable;

    public function __construct(public readonly Workspace $workspace) {}
}
