<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Actions\BlockChat;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\ChatBlock;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Volvió a escribir alguien que solo se pudo silenciar aquí (0.80.0, `ChatBlock`): ahora sí está dentro de las 24 horas en las que
 * WhatsApp deja bloquear, o Meta puede aceptarlo esta vez.
 */
final class BlockAtProvider implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $workspaceIdValue, public string $conversationId)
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

    public function handle(BlockChat $block): void
    {
        $chat = Conversation::query()->find($this->conversationId);
        if ($chat === null || ! $chat->isBlocked() || ! in_array($chat->blocked_scope, [ChatBlock::WINDOW, ChatBlock::FAILED], true)) {
            return;
        }
        $block->atProvider($chat);
        if ($chat->blocked_scope === ChatBlock::PROVIDER) {
            event(new InboxUpdated($chat->workspace_id, $chat->publicId(), 'blocked', $chat->assignee_id));
        }
    }
}
