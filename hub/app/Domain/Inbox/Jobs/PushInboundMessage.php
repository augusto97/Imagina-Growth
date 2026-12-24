<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Says\SaysRouting;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * El aviso al celular de un mensaje nuevo (0.77.0), fuera del webhook: ahora sale uno por mensaje y llamar al servicio de
 * push de cada navegador no puede hacer esperar a Meta. Solo lleva los ID; el texto se lee al enviarlo.
 *
 * Una nota de voz espera unos segundos a su transcripción para que el aviso diga qué dijo; si no llega, sale igual.
 */
final class PushInboundMessage implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const WAIT_SECONDS = 5;

    private const MAX_WAITS = 4;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public string $workspaceIdValue, public string $conversationId, public int $waits = 0)
    {
        $this->onQueue('messages:push');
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

    public function handle(InboxAlerts $alerts): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $chat = Conversation::query()->find($this->conversationId);
        if ($workspace === null || $chat === null) {
            return;
        }
        $last = ChatPreview::last($chat);
        // También mientras se decide a quién le toca por lo que dijo (0.93.0, `SaysRouting`): le suena a esa persona y no a todas.
        if ($last !== null && $this->waits < self::MAX_WAITS && (self::transcribing($last) || SaysRouting::held($chat))) {
            self::dispatch($this->workspaceIdValue, $this->conversationId, $this->waits + 1)->delay(now()->addSeconds(self::WAIT_SECONDS));

            return;
        }
        $alerts->inbound($workspace, $chat, $chat->assignee_id);
    }

    private static function transcribing(Message $message): bool
    {
        return (MediaUnderstanding::state($message, MediaUnderstanding::TRANSCRIPT)['status'] ?? null) === 'pending';
    }
}
