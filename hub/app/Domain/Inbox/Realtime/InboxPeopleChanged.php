<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Realtime;

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Una persona que atiende cambió de estado o llegó la hora en que dijo que volvía (0.88.0, `Actions\SetInboxStatus`,
 * `Jobs\AskIfBack`): va por el canal de la bandeja con su id público y nada más. Los aparatos de esa persona vuelven a pedir su
 * estado, así una pausa puesta en el computador se ve enseguida en el celular; los demás, quién está atendiendo.
 */
final class InboxPeopleChanged implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public readonly string $workspaceId, public readonly string $userId) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('workspace.'.Workspace::ID_PREFIX.'_'.$this->workspaceId.'.inbox')];
    }

    public function broadcastAs(): string
    {
        return 'inbox.people';
    }

    /** @return array<string, string> */
    public function broadcastWith(): array
    {
        return ['user' => User::ID_PREFIX.'_'.$this->userId];
    }
}
