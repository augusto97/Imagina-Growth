<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Listeners;

use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Says\Jobs\ReadSaysJob;
use App\Domain\Inbox\Says\PhraseList;
use App\Domain\Inbox\Says\SaidText;
use App\Domain\Inbox\Says\Worth;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Llega un mensaje (0.93.0, «Si el cliente dice…»): si el negocio tiene alguna frase en uso y el mensaje puede decir algo, se manda a leer. Corre
 * dentro del webhook: con ninguna frase en uso solo lee una clave de Redis, y nunca llama a la IA.
 */
final class ReadOnArrival
{
    public function __construct(private readonly PhraseList $phrases, private readonly CurrentWorkspace $current) {}

    public function handle(InboundMessageReceived $event): void
    {
        if ($event->conversationId === null || $event->optedOutByKeyword || $this->phrases->inUse($event->workspaceId) === []) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($event): void {
            $message = Message::query()->find($event->messageId);
            if ($message !== null && self::reads($message)) {
                ReadSaysJob::soon($event->workspaceId, (string) $event->conversationId, $message->id);
            }
        });
    }

    /** ¿Este mensaje se manda a leer? Un saludo, un «ok», un emoji o un botón no; una nota de voz o una foto, cuando se entienda. */
    public static function reads(Message $message): bool
    {
        return SaidText::waiting($message) || Worth::says(SaidText::of($message));
    }
}
