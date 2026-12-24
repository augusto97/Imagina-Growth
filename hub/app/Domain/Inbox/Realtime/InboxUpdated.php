<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Realtime;

use App\Domain\Inbox\Models\InboxTeam;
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
use Illuminate\Support\Facades\DB;

/**
 * Algo cambió en una conversación (entrante, envío, asignación, estado). Va por
 * el canal privado `workspace.{ws_…}.inbox` (hub/CLAUDE.md §13) solo con IDs: la
 * bandeja vuelve a pedir lo que necesita. Sin Reverb configurado, la SPA consulta
 * cada 5 s (con Reverb conectado, cada 30 s).
 *
 * Sale en el momento, después del commit (0.10.3): antes iba por la cola `default`, la última en atenderse, y un
 * mensaje podía tardar en aparecer lo que tardaran las proyecciones o la IA. Avisar a Reverb es una llamada local de
 * milisegundos (con tiempos máximos cortos en `broadcasting.connections.reverb.client_options`); si falla, se
 * reporta y sigue (`ShouldRescue`): la bandeja lo verá en su siguiente consulta.
 */
final class InboxUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public readonly string $workspaceId,
        public readonly string $conversationId,
        public readonly string $reason,
        public readonly ?string $assigneeId = null,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        // El id público del espacio de trabajo (ws_…), el mismo que usa la SPA.
        return [new PrivateChannel('workspace.'.Workspace::ID_PREFIX.'_'.$this->workspaceId.'.inbox')];
    }

    public function broadcastAs(): string
    {
        return 'inbox.updated';
    }

    private function teamId(): ?string
    {
        // Solo lo que avisa (un mensaje, un traspaso o una pregunta de la IA, 0.87.0) y está sin dueño.
        if ($this->assigneeId !== null || ! in_array($this->reason, ['inbound', 'handoff', 'question'], true)) {
            return null;
        }
        $id = PrefixedId::decode(Conversation::ID_PREFIX, $this->conversationId);
        $team = $id === null ? null : DB::table('conversations')->where('workspace_id', $this->workspaceId)->where('id', $id)->value('team_id');

        return is_string($team) ? $team : null;
    }

    /**
     * `team` (0.78.0): el equipo en cuya cola espera un chat sin dueño, para avisar también a sus miembros aunque no vean
     * todos los chats.
     *
     * @return array<string, string|null>
     */
    public function broadcastWith(): array
    {
        // El dueño del chat con su id público (usr_…), para que cada navegador sepa si el aviso es suyo (0.9.0).
        $team = $this->teamId();

        return ['conversation' => $this->conversationId, 'reason' => $this->reason,
            'assignee' => $this->assigneeId !== null ? PrefixedId::encode(User::ID_PREFIX, $this->assigneeId) : null]
            + ($team !== null ? ['team' => PrefixedId::encode(InboxTeam::ID_PREFIX, $team)] : []);
    }
}
