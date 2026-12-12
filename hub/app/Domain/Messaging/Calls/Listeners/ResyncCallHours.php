<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Listeners;

use App\Domain\Messaging\Calls\Jobs\SyncCallHoursJob;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Workspaces\Events\WorkspaceHoursChanged;

/**
 * Cambió el horario del negocio (0.35.0): el horario de llamadas de Meta se vuelve a mandar en la cola (nunca dentro de
 * la petición), solo si el interruptor de la plataforma está encendido.
 */
final class ResyncCallHours
{
    public function handle(WorkspaceHoursChanged $event): void
    {
        if (CallingAccount::platformOn()) {
            SyncCallHoursJob::dispatch($event->workspace->id);
        }
    }
}
