<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Responder un correo (0.96.0, docs/diseno/correo-que-entra.md §4). La dirección que recibe no envía: la respuesta sale por el correo del
 * negocio, a la dirección desde la que esa persona escribió, con el mismo asunto y dentro del mismo hilo de su buzón. **El** lugar donde se
 * decide; lo usa el despachador, así que da igual quién la escriba (una persona, el agente, una automatización).
 *
 * El mensaje queda con la cuenta que lo envió, no con la que recibe: así sus rebotes y su estado son los del correo del negocio. De qué chat
 * es lo dice `messages.conversation_id`.
 */
final readonly class MailReply
{
    /** Los de antes que se nombran: el primero del hilo y los últimos. */
    private const REFERENCES = 10;

    /** @param array{from?: string, reply_to: string, in_reply_to?: string, references?: list<string>} $mail lo que va en `payload.mail` */
    private function __construct(public ChannelAccount $sender, public Conversation $chat, public string $to, public string $subject, public array $mail) {}

    /**
     * null si ese chat ya no está o no hay por dónde mandarla (`SendPolicy` lo dice antes con sus palabras).
     *
     * @param  string|null  $chatId  el chat; sin esto, el último de esa persona en esa dirección
     * @param  string|null  $quoted  a cuál de sus correos responde; sin esto, al último
     */
    public static function for(Workspace $workspace, ChannelAccount $mailbox, Contact $contact, ?string $chatId, ?string $quoted = null): ?self
    {
        $box = Mailboxes::of($mailbox);
        $sender = $box !== null ? self::sender($workspace, $box) : null;
        $chat = Conversation::query()->where('channel_account_id', $mailbox->id)->where('contact_id', $contact->id)
            ->when($chatId !== null, fn ($q) => $q->whereKey($chatId))->orderByDesc('last_message_at')->first();
        if ($box === null || $sender === null || $chat === null) {
            return null;
        }
        $theirs = fn () => Message::query()->where('conversation_id', $chat->id)->where('direction', 'in');
        $answered = ($quoted !== null ? $theirs()->whereKey($quoted)->first() : null) ?? $theirs()->orderByDesc('id')->first();
        $written = ((array) ($answered?->payload))['mail'] ?? null;
        $to = is_array($written) && is_string($written['from'] ?? null) ? $written['from'] : (string) $contact->email;

        return new self($sender, $chat, $to, 'Re: '.($chat->subject ?? __('tu correo')), array_filter([
            'from' => self::from($sender, $box),
            'reply_to' => $box->public_address ?? Mailboxes::address($box),
        ] + self::thread($answered), fn (mixed $v): bool => $v !== null && $v !== []));
    }

    /**
     * Por dónde salen las respuestas de una dirección: el correo del negocio con ese mismo dominio, el de siempre o, si no conectó ninguno,
     * el de la plataforma con su nombre. null si no hay por dónde.
     */
    public static function sender(Workspace $workspace, InboundMailbox $box): ?ChannelAccount
    {
        $accounts = ChannelAccount::query()->sends()->where('channel', Channel::Email->value)->whereIn('status', ChannelAccount::CONNECTED)
            ->orderByDesc('is_default')->orderBy('created_at')->get()->filter(fn (ChannelAccount $a): bool => $a->acceptsSends());

        return $accounts->first(fn (ChannelAccount $a): bool => self::from($a, $box) !== null) ?? $accounts->first()
            ?? (PlatformMail::covers($workspace, Channel::Email, MessageKind::Service) ? PlatformMail::account($workspace) : null);
    }

    /**
     * La dirección a la que escribió la persona, si esa cuenta puede enviar con ella; null si sale con la suya de siempre. Con Amazon alcanza
     * con que el dominio esté verificado; en los demás no se sabe, y un remitente que no reconocen se rechaza.
     */
    private static function from(ChannelAccount $sender, InboundMailbox $box): ?string
    {
        $address = $box->public_address;
        if ($address === null) {
            return null;
        }
        $same = $sender->provider === 'ses' ? strtolower((string) $sender->credential('domain')) === substr((string) strrchr($address, '@'), 1)
            : strtolower((string) $sender->credential('from_email')) === $address;

        return $same ? $address : null;
    }

    /**
     * Las cabeceras que dejan la respuesta en el mismo hilo de su buzón. Solo si ese correo lo mandó la persona: el que llega del formulario
     * de la web o lo reenvió alguien del negocio, ella no lo tiene.
     *
     * @return array{in_reply_to?: string, references?: list<string>}
     */
    private static function thread(?Message $answered): array
    {
        $mail = $answered !== null ? InboundEmail::query()->where('message_id', $answered->id)->first() : null;
        $id = $mail?->envelope['message_id'] ?? null;
        if ($mail === null || ! is_string($id) || $id === '' || ($mail->envelope['from'] ?? null) !== ($mail->writer['email'] ?? null)) {
            return [];
        }
        $before = array_values(array_filter((array) ($mail->envelope['references'] ?? []), fn (mixed $r): bool => is_string($r) && $r !== '' && $r !== $id));
        if (count($before) >= self::REFERENCES) {
            $before = [$before[0], ...array_slice($before, 2 - self::REFERENCES)];
        }

        return ['in_reply_to' => $id, 'references' => [...$before, $id]];
    }
}
