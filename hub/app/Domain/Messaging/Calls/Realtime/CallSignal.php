<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Realtime;

use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * La señal de una llamada de WhatsApp (0.35.0) por el canal privado de cada persona
 * `workspace.{ws_…}.calls.{usr_…}` (`routes/channels.php`: solo esa persona y con «Contestar llamadas»). Solo IDs: la
 * bandeja pide la llamada y la oferta SDP por `GET inbox/calls/{id}`, que vuelve a revisar el permiso.
 *
 * - `call.ringing`: le está sonando a esa persona.
 * - `call.stopped`: dejó de sonarle (la contestó otra persona, la rechazaron, colgó el cliente o se acabó el tiempo).
 * - `call.ended`: terminó la llamada que esa persona tenía contestada (o hizo, 0.36.0).
 * - `call.connect` (0.36.0): llegó la respuesta SDP de Meta a la llamada que esa persona hizo (la pide por
 *   `GET inbox/calls/{id}`).
 * - `call.accepted` (0.36.0): la persona llamada contestó.
 */
final class CallSignal implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, InteractsWithSockets;

    public const EVENTS = ['call.ringing', 'call.stopped', 'call.ended', 'call.connect', 'call.accepted'];

    public function __construct(
        public readonly string $workspaceId,
        public readonly string $userId,
        public readonly string $event,
        public readonly string $callId,
        public readonly ?string $conversationId = null,
        public readonly ?string $status = null,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('workspace.'.Workspace::ID_PREFIX.'_'.$this->workspaceId.'.calls.'.PrefixedId::encode(User::ID_PREFIX, $this->userId))];
    }

    public function broadcastAs(): string
    {
        return $this->event;
    }

    /** @return array<string, string|null> */
    public function broadcastWith(): array
    {
        return [
            'call' => PrefixedId::encode(Call::ID_PREFIX, $this->callId),
            'conversation' => $this->conversationId !== null ? PrefixedId::encode(Conversation::ID_PREFIX, $this->conversationId) : null,
            'status' => $this->status,
        ];
    }
}
