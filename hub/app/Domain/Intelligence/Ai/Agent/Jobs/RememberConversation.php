<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Intelligence\Ai\Agent\Actions\UpdateContactMemory;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;

/**
 * Actualiza lo que el agente recuerda de la persona del chat (0.12.0, cola `ai`, fuera de la respuesta). Sale unos
 * segundos después de que la IA conversa (`igr-ai.learning.memory_delay_seconds`) y es único por conversación hasta
 * que empieza: una conversación seguida se lee una vez. Si la persona escribió en esos segundos (la conversación sigue
 * viva), vuelve a mirar más tarde; al último intento lee lo que haya. Solo lleva IDs: el texto se lee cifrado de la base.
 */
final class RememberConversation implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public int $timeout = 90;

    public int $uniqueFor = 300;

    public function __construct(public string $workspaceIdValue, public string $conversationId)
    {
        $this->onQueue('ai');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->conversationId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(UpdateContactMemory $memory): void
    {
        $conversation = Conversation::query()->find($this->conversationId);
        if ($conversation === null) {
            return;
        }
        $calm = max(0, (int) config('igr-ai.learning.memory_delay_seconds', 45));
        $last = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')->max('created_at');
        if ($calm > 0 && $last !== null && Carbon::parse((string) $last)->greaterThan(now()->subSeconds($calm)) && $this->attempts() < $this->tries) {
            $this->release($calm);

            return;
        }
        $memory->fromConversation($conversation);
    }
}
