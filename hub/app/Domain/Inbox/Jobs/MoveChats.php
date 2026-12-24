<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Actions\TransferChats;
use App\Domain\Inbox\Models\ChatTransfer;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * La tanda que sigue de unos chats que se están pasando o devolviendo (0.88.0, `TransferChats`): cada una es una transacción que
 * guarda por dónde va, así que repetirla no mueve nada dos veces. Si falla del todo, los que faltaban siguen con quien los tenía.
 */
final class MoveChats implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public int $timeout = 90;

    /** @var list<int> */
    public array $backoff = [2, 10, 30];

    public function __construct(public string $workspaceIdValue, public string $transferId)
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

    public function handle(TransferChats $transfers): void
    {
        $transfer = ChatTransfer::query()->find($this->transferId);
        if ($transfer !== null && $transfer->working()) {
            $transfers->advance($transfer);
        }
    }

    public function failed(?Throwable $e): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace !== null) {
            app(CurrentWorkspace::class)->run($workspace, fn () => app(TransferChats::class)->giveUp($this->transferId));
        }
    }
}
