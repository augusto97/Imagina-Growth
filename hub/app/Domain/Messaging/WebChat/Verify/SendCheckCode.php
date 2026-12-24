<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Busca de quién es ese correo o ese WhatsApp y le manda el código (0.90.0, docs/diseno/conexiones-abiertas.md §6). Al navegador ya
 * se le contestó lo mismo que a cualquiera: aquí, y no en la petición, se sabe si es de alguien.
 *
 * Si no es de nadie no se manda nada: nadie usa el chat para molestar a otro ni para averiguar si es cliente. La fila queda igual que
 * las demás (con la huella de un código que nadie tiene) y el equipo lo ve en el chat, para ayudarle.
 *
 * Cifrado en la cola: lleva un correo o un teléfono.
 */
final class SendCheckCode implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $workspaceIdValue, public string $checkId, public string $to)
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

    public function handle(CurrentWorkspace $current, CheckMessage $message): void
    {
        $workspace = $current->get();
        $check = WebChatCheck::query()->find($this->checkId);
        $chat = $check !== null ? Conversation::query()->find($check->conversation_id) : null;
        if ($check === null || $chat === null || $check->code_hash !== null || ! $check->waitsForCode(CheckRules::get('attempts', 5))) {
            return;
        }
        ['contact' => $person, 'others' => $others] = CheckPerson::find((string) $check->channel, (string) $check->to_bidx, $chat->contact_id);
        $code = CheckCode::make();
        // La huella primero: el código no sale si no se puede comprobar.
        $check->forceFill(['contact_id' => $person?->id, 'code_hash' => CheckCode::hash($check->id, $code), 'sent_at' => now()])->save();
        $error = null;
        if ($person === null) {
            $error = 'nobody';
        } else {
            $result = $message->send($workspace, $check, $person->id, $this->to, $code);
            $error = $result->sent() ? null : mb_substr((string) $result->reason, 0, 40);
        }
        if ($error !== null) {
            $check->forceFill(['send_error' => $error])->save();
            ConversationEvent::record($workspace->id, $chat->id, 'identity_check', 'system', ['state' => 'unsent', 'channel' => $check->channel, 'to' => $check->to_mask, 'reason' => $error]);
        } elseif ($others > 0) {
            ConversationEvent::record($workspace->id, $chat->id, 'identity_check', 'system', ['state' => 'shared', 'channel' => $check->channel, 'to' => $check->to_mask]);
        }
        event(new InboxUpdated($workspace->id, $chat->publicId(), 'identity', $chat->assignee_id));
    }
}
