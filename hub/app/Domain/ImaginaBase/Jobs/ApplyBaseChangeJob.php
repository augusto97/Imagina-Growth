<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Jobs;

use App\Domain\ImaginaBase\Actions\ApplyBaseChange;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Un aviso de Base aplicado en Growth (0.64.0, cola `default`, cifrado: lleva las celdas del registro, que pueden ser
 * datos personales). Sale con unos segundos de espera para que el envío que creó el registro alcance a guardar el
 * enlace (así el eco de lo que Growth mismo creó no se toma por un registro nuevo).
 */
final class ApplyBaseChangeJob implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const DELAY_SECONDS = 20;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @param  array<string, mixed>  $cells
     * @param  list<int>|null  $changed
     */
    public function __construct(public string $syncId, public string $workspaceIdValue, public string $event, public int $recordId, public array $cells, public ?array $changed)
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

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(ApplyBaseChange $apply): void
    {
        $sync = BaseSync::query()->find($this->syncId);
        if ($sync !== null) {
            $apply->handle($sync, $this->event, $this->recordId, $this->cells, $this->changed);
        }
    }
}
