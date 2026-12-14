<?php

declare(strict_types=1);

namespace App\Domain\Platform\Legal\Jobs;

use App\Domain\Platform\Legal\Actions\DeleteMetaUserData;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Cumple un pedido de borrado de Meta fuera de la petición (Meta espera la respuesta enseguida). Va cifrado en la cola
 * porque lleva el identificador de Facebook. No es de un espacio de trabajo: la persona pudo conectar la app en varios.
 */
final class ProcessPlatformDeletionRequest implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800, 7200];

    public function __construct(public string $requestId, public string $subject)
    {
        $this->onQueue('default');
    }

    public function handle(DeleteMetaUserData $delete): void
    {
        $delete->handle($this->requestId, $this->subject);
    }
}
