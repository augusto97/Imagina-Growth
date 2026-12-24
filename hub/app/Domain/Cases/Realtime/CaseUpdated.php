<?php

declare(strict_types=1);

namespace App\Domain\Cases\Realtime;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Un caso cambió (0.91.0): la lista, la hoja abierta y la franja del chat vuelven a pedir lo suyo, y dos personas en el mismo caso ven lo que
 * hace la otra. Va por el canal de la bandeja solo con IDs: quien no puede ver ese caso no se entera de nada más. Sin Reverb, el panel pregunta
 * cada tanto.
 */
final class CaseUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, InteractsWithSockets;

    /** @param  string  $reason  qué pasó (`CaseMoved::$kind`) */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $caseId,
        public readonly ?string $conversationId,
        public readonly ?string $contactId,
        public readonly string $reason,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('workspace.'.PrefixedId::encode(Workspace::ID_PREFIX, $this->workspaceId).'.inbox')];
    }

    public function broadcastAs(): string
    {
        return 'case.updated';
    }

    /** @return array{case: string, conversation: string|null, contact: string|null, reason: string} */
    public function broadcastWith(): array
    {
        return [
            'case' => PrefixedId::encode(SupportCase::ID_PREFIX, $this->caseId),
            'conversation' => $this->conversationId !== null ? PrefixedId::encode(Conversation::ID_PREFIX, $this->conversationId) : null,
            'contact' => $this->contactId !== null ? PrefixedId::encode(Contact::ID_PREFIX, $this->contactId) : null,
            'reason' => $this->reason,
        ];
    }
}
