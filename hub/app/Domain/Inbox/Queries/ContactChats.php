<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * El chat de una persona visto desde otro módulo (K2, 0.27.0: el panel del lead, su tarjeta y la cita): el chat más
 * reciente que quien mira puede abrir y sus últimos mensajes. Con los permisos de la bandeja: sin `ws.useInbox` no hay
 * nada, y quien solo ve sus chats asignados (rol agente) no ve los mensajes de los demás; solo sabe que lo atiende otra
 * persona del equipo (`taken`). «Abrir chat» va siempre a `bandeja?contacto={id}` (StartConversation).
 *
 * @phpstan-type ChatMessage array{direction: string, text: string|null, type: string, at: string|null}
 * @phpstan-type ContactChat array{conversation_id: string|null, channel: string|null, status: string|null, taken: bool, can_start: bool, last_message_at: string|null, messages: list<ChatMessage>}
 */
final class ContactChats
{
    public const MESSAGES = 3;

    public function __construct(private readonly InboxQuery $inbox) {}

    /**
     * Para quien hace la petición, con sus permisos.
     *
     * @param  array<int, string>  $contactIds  ids internos (se quitan repetidos y vacíos)
     * @return array<string, ContactChat>|null por id interno del contacto; null si no usa la bandeja
     */
    public function forViewer(array $contactIds, int $messages = self::MESSAGES): ?array
    {
        if (! Gate::allows('ws.useInbox')) {
            return null;
        }

        return $this->peek($contactIds, (string) Auth::id(), Gate::allows('ws.viewAllContacts'), $messages);
    }

    /**
     * @param  array<int, string>  $contactIds  ids internos (se quitan repetidos y vacíos)
     * @return array<string, ContactChat> por id interno del contacto (todos los pedidos, con o sin chat)
     */
    public function peek(array $contactIds, string $userId, bool $seesAll, int $messages = self::MESSAGES): array
    {
        $ids = array_values(array_unique(array_filter($contactIds, fn ($id) => $id !== '')));
        if ($ids === []) {
            return [];
        }

        // El chat más reciente de cada persona entre los que quien mira puede abrir (los que nunca tuvieron mensajes, al final).
        $picked = [];
        $visible = $this->inbox->visible(Conversation::query()->whereIn('contact_id', $ids), $userId, $seesAll)
            ->orderByRaw('last_message_at IS NULL')->orderByDesc('last_message_at')->orderByDesc('id')
            ->get(['id', 'contact_id', 'channel_account_id', 'status', 'last_message_at']);
        foreach ($visible as $c) {
            $picked[(string) $c->contact_id] ??= $c;
        }
        $without = array_values(array_diff($ids, array_keys($picked)));
        $taken = $without === [] ? [] : array_flip(Conversation::query()->whereIn('contact_id', $without)->distinct()->pluck('contact_id')->map(fn ($id) => (string) $id)->all());
        $withPhone = $without === [] ? [] : array_flip(Contact::query()->whereIn('id', $without)->whereNotNull('phone')->where('phone', '!=', '')->pluck('id')->map(fn ($id) => (string) $id)->all());
        $canStart = $withPhone !== [] && ChannelAccount::defaultFor(Channel::WhatsApp) !== null;

        $channels = ChannelAccount::query()->whereIn('id', array_values(array_unique(array_map(fn (Conversation $c) => (string) $c->channel_account_id, $picked))))
            ->get(['id', 'channel'])->mapWithKeys(fn (ChannelAccount $a) => [(string) $a->id => $a->channel->value])->all();
        $recent = $this->lastMessages(array_values(array_map(fn (Conversation $c) => (string) $c->id, $picked)), max(1, $messages));

        $out = [];
        foreach ($ids as $id) {
            $c = $picked[$id] ?? null;
            $out[$id] = [
                'conversation_id' => $c?->publicId(),
                'channel' => $c !== null ? ($channels[(string) $c->channel_account_id] ?? null) : null,
                'status' => $c?->status,
                'taken' => $c === null && isset($taken[$id]),
                'can_start' => $c === null && ! isset($taken[$id]) && $canStart && isset($withPhone[$id]),
                'last_message_at' => $c?->last_message_at?->toIso8601String(),
                'messages' => $c !== null ? ($recent[(string) $c->id] ?? []) : [],
            ];
        }

        return $out;
    }

    /**
     * Los últimos `$n` mensajes de cada chat (sin los que nunca salieron), del más viejo al más nuevo, en dos consultas.
     *
     * @param  list<string>  $conversationIds
     * @return array<string, list<ChatMessage>>
     */
    private function lastMessages(array $conversationIds, int $n): array
    {
        if ($conversationIds === []) {
            return [];
        }
        $ranked = Message::query()->whereIn('conversation_id', $conversationIds)->whereIn('direction', ['in', 'out'])
            ->whereNotIn('status', ['denied', 'skipped'])
            ->select('id')->selectRaw('ROW_NUMBER() OVER (PARTITION BY conversation_id ORDER BY created_at DESC, id DESC) AS rn');
        $ids = DB::query()->fromSub($ranked, 'm')->where('rn', '<=', $n)->pluck('id')->all();
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Message::query()->whereIn('id', $ids)->orderBy('created_at')->orderBy('id')->get() as $m) {
            $out[(string) $m->conversation_id][] = self::line($m);
        }

        return $out;
    }

    /** @return ChatMessage */
    private static function line(Message $m): array
    {
        $payload = (array) $m->payload;
        $text = is_string($payload['text'] ?? null) && trim($payload['text']) !== ''
            ? (string) $payload['text']
            : (is_array($payload['wa'] ?? null) ? '['.(string) ($payload['wa']['name'] ?? __('plantilla')).']' : null);

        return [
            'direction' => (string) $m->direction,
            'text' => $text !== null ? mb_substr($text, 0, 160) : null,
            'type' => (string) ($payload['type'] ?? 'text'),
            'at' => $m->created_at?->toIso8601String(),
        ];
    }
}
