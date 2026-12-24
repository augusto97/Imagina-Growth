<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Actions\HeldSends;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Suelta un envío que se podía deshacer si la pantalla no lo hizo a su hora (0.88.0, `HeldSends`): se cerró la pestaña o se fue la señal.
 * Si ya salió o lo deshicieron, no hace nada. Va por la cola del chat: es una respuesta que el cliente está esperando.
 */
final class ReleaseHeldSend implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Después lo retoma `igr:inbox:held`, cada minuto. */
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [2, 5, 10, 30];

    public int $timeout = 30;

    public function __construct(public string $workspaceIdValue, public string $heldId)
    {
        $this->onQueue('messages:live');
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

    public function handle(HeldSends $held): void
    {
        $row = $held->releaseDue($this->heldId);
        if ($row !== null && in_array($row->status, ['held', 'releasing'], true)) {
            $this->release(3); // otro proceso está mandando lo de ese chat: se vuelve a mirar
        }
    }
}
