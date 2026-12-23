<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Jobs;

use App\Domain\Privacy\Actions\FinishErasure;
use App\Domain\Privacy\Models\DataRequest;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * La segunda mitad del borrado de una persona (cumplimiento.md §9, 0.84.0): su actividad en ClickHouse. Si no responde, se
 * intenta otra vez con más espera, y cada hora `igr:privacy:finish` vuelve a encolar lo que siga a medias. Solo lleva el ID
 * de la solicitud: a quién hay que borrar está cifrado en ella.
 */
final class EraseActivity implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 6;

    public int $timeout = 300;

    /** Mientras haya uno en camino no entra otro; después, el comando de cada hora lo puede volver a encolar. */
    public int $uniqueFor = 900;

    /** @var list<int> */
    public array $backoff = [30, 60, 300, 900, 1800];

    public function __construct(public string $workspaceIdValue, public string $requestId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return RedisKey::for($this->workspaceIdValue, 'erase:'.$this->requestId);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(FinishErasure $finish, CurrentWorkspace $current): void
    {
        $request = DataRequest::query()->find($this->requestId);
        if ($request === null || $request->status !== DataRequest::ERASING) {
            return;
        }
        try {
            $finish->handle($current->get(), $request);
        } catch (Throwable $e) {
            // Sin el mensaje: el de ClickHouse repite la consulta, con los identificadores de la persona.
            Log::warning('igr.privacy.erase_retry', ['workspace' => $this->workspaceIdValue, 'request' => $this->requestId, 'attempt' => $this->attempts(), 'error' => $e::class]);
            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 1800);
            }
        }
    }
}
