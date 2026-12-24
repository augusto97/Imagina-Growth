<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Actions\SendToChats;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * El siguiente chat de una respuesta rápida que se manda a varios (0.88.0, `SendToChats`): uno por trabajo y una fila por número, para ir
 * a un mensaje por segundo. Va con lo que se escribe en el chat (`messages:live`). Repetirlo no manda nada dos veces; si se pierde, lo
 * retoma `igr:inbox:later`.
 *
 * `$chain` distingue esta fila de otra: si `igr:inbox:later` empezó una nueva, la de antes no sigue y el número no va al doble.
 */
final class SendToNextChat implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [2, 10];

    public function __construct(public string $workspaceIdValue, public string $sendId, public string $accountId, public string $chain)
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

    public function handle(SendToChats $sends): void
    {
        $sends->step($this->sendId, $this->accountId, $this->chain);
    }
}
