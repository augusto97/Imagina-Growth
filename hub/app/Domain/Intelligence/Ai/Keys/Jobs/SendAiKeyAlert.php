<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Jobs;

use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Avisa a dueños y administradores que la clave de IA del negocio dejó de servir (0.77.0) o, sin `code`, que ya sirve otra
 * vez. En la cola de siempre y no en la de la IA: los correos no hacen esperar al cliente que escribió.
 */
final class SendAiKeyAlert implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Un intento: el aviso sale una vez, aunque un correo falle. */
    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $workspaceIdValue, public string $keyId, public ?string $code, public string $model)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(ConnectionAlerts $alerts): void
    {
        $key = AiProviderKey::query()->find($this->keyId);
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($key !== null && $workspace !== null) {
            $alerts->aiKey($workspace, $key, $this->code, $this->model);
        }
    }
}
