<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Intelligence\Ai\Agent\Jobs\AnswerAfterCheck;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\WebChat\WebChatPulse;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Closure;

/**
 * Lo que sigue cuando comprobó quién es (0.90.0): el equipo lo ve en el chat y a la persona se le contesta lo que había preguntado
 * sin que lo repita. Si atiende la IA, vuelve sola con la respuesta (`AnswerAfterCheck`); si atiende una persona, se le avisa.
 */
final class AfterCheck
{
    /**
     * @param  array{chat: string, from: string|null, left: string|null}  $moved  lo que devolvió `HandOver`
     * @param  Closure(Conversation): void|null  $before  lo que va en el chat antes de contestarle
     * @param  bool  $more  el código venía con algo más: quien guarda ese mensaje despacha `AnswerAfterCheck` después (`WebChat::send`)
     * @return Conversation el chat donde sigue
     */
    public function handle(Workspace $workspace, Conversation $was, WebChatCheck $check, array $moved, ?Closure $before = null, bool $more = false): Conversation
    {
        $chat = Conversation::query()->findOrFail($moved['chat']);
        $public = fn (string $id): string => PrefixedId::encode(Conversation::ID_PREFIX, $id);
        ConversationEvent::record($workspace->id, $chat->id, 'identity_check', 'contact', array_filter([
            'state' => 'verified', 'channel' => $check->channel, 'to' => $check->to_mask, 'from' => $moved['left'] !== null ? $public($moved['left']) : null,
        ]));
        if ($moved['left'] !== null) {
            ConversationEvent::record($workspace->id, $moved['left'], 'identity_check', 'contact', ['state' => 'moved', 'chat' => $public($chat->id)]);
            WebChatPulse::touch($workspace->id, $moved['left']);
        }
        if ($before !== null) {
            $before($chat);
            $chat->refresh();
        }
        if ($chat->status === 'closed' && ! $chat->isBlocked()) {
            // Se cerró mientras buscaba el código: hay alguien esperando su respuesta.
            $chat->forceFill(['status' => 'open', 'opened_at' => now(), 'resolved_at' => null, 'first_response_seconds' => null, 'ai_routed_at' => null])->save();
        }
        WebChatPulse::touch($workspace->id, $chat->id);
        event(new InboxUpdated($workspace->id, $chat->publicId(), 'identity', $chat->assignee_id));
        if (! $more) {
            AnswerAfterCheck::dispatch($workspace->id, $check->id)->afterCommit();
        }

        return $chat;
    }

    /** Le contesta una persona: el chat vuelve a esperar respuesta y quien lo atiende, o quien se lo pidió, lo sabe. */
    public static function tellTeam(Workspace $workspace, Conversation $chat, WebChatCheck $check): void
    {
        if ($chat->status !== 'closed' && $chat->awaiting_since === null) {
            $chat->forceFill(['awaiting_since' => now()])->save();
        }
        event(new InboxUpdated($workspace->id, $chat->publicId(), 'identity', $chat->assignee_id));
        $people = array_values(array_unique(array_filter([$chat->assignee_id, $check->asked_user_id])));
        if ($people === []) {
            return;
        }
        $name = trim((string) Contact::query()->find($chat->contact_id)?->first_name);
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.identity_verified', group: 'conversations',
            title: $name !== '' ? __(':name ya comprobó quién es', ['name' => $name]) : __('La persona del chat ya comprobó quién es'),
            body: $check->channel === WebChatCheck::WHATSAPP
                ? __('Escribió el código que le llegó al WhatsApp. Ya puedes darle los datos de sus pedidos, sus citas y sus sesiones.')
                : __('Escribió el código que le llegó al correo. Ya puedes darle los datos de sus pedidos, sus citas y sus sesiones.'),
            path: 'bandeja/'.$chat->publicId(), dedupe: 'identity-check:'.$check->id,
            subjectType: 'conversation', subjectId: $chat->id, userIds: $people, contactId: $chat->contact_id,
        ));
    }
}
