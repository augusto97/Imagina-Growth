<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Email\Inbound\MailHtml;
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

    /**
     * @param  array{from?: string, reply_to: string, in_reply_to?: string, references?: list<string>, signature?: string, quotes?: string}  $mail  lo que va en `payload.mail`: también su firma y el mensaje que se cita debajo (`MailLetter::whole`)
     * @param  list<array{email: string, name?: string}>  $cc
     * @param  bool  $older  responde a uno que no es el último: el hilo muestra a cuál
     */
    private function __construct(public ChannelAccount $sender, public Conversation $chat, public string $to, public string $subject, public array $mail, public array $cc, public bool $older = false) {}

    /**
     * null si ese chat ya no está o no hay por dónde mandarla (`SendPolicy` lo dice antes con sus palabras).
     *
     * @param  string|null  $chatId  el chat; sin esto, el último de esa persona en esa dirección
     * @param  string|null  $quoted  a cuál de sus correos responde; sin esto, al último
     * @param  array{text?: string, cc?: mixed, signed_by?: string|null}  $letter  lo que se escribió, a quién va en copia y quién firma
     */
    public static function for(Workspace $workspace, ChannelAccount $mailbox, Contact $contact, ?string $chatId, ?string $quoted = null, array $letter = []): ?self
    {
        $box = Mailboxes::of($mailbox);
        $sender = $box !== null ? self::sender($workspace, $box) : null;
        $chat = Conversation::query()->where('channel_account_id', $mailbox->id)->where('contact_id', $contact->id)
            ->when($chatId !== null, fn ($q) => $q->whereKey($chatId))->orderByDesc('last_message_at')->first();
        if ($box === null || $sender === null || $chat === null) {
            return null;
        }
        $answered = self::answered($chat, $quoted);
        $to = self::address($answered, $contact);
        if ($to === null) {
            return null;
        }

        return new self($sender, $chat, $to, self::subject($chat, $answered !== null), array_filter([
            'from' => self::from($sender, $box),
            'reply_to' => $box->public_address ?? Mailboxes::address($box),
            'signature' => MailSignatures::for($workspace, $letter['signed_by'] ?? null, $letter['text'] ?? ''),
            'quotes' => $answered?->id,
        ] + self::thread($answered), fn (mixed $v): bool => $v !== null && $v !== []),
            array_values(array_filter(MailCopies::still($workspace, $letter['cc'] ?? null), fn (array $one): bool => $one['email'] !== $to)),
            $answered !== null && $quoted !== null && $answered->id !== self::answered($chat, null)?->id);
    }

    /**
     * Cómo saldría una respuesta en ese chat, para decirlo antes de escribir: a quién, con qué dirección y si es la del negocio. `ready` es false
     * si no hay por dónde mandarla.
     *
     * @return array{to: string|null, subject: string, ready: bool, from: string|null, own: bool, public: string|null, others: list<array{email: string, name?: string}>}
     */
    public static function preview(Workspace $workspace, ChannelAccount $mailbox, Conversation $chat): array
    {
        $box = Mailboxes::of($mailbox);
        $sender = $box !== null ? self::sender($workspace, $box) : null;
        $contact = $chat->contact_id !== null ? Contact::query()->find($chat->contact_id) : null;
        $answered = self::answered($chat, null);
        $own = $sender !== null && $box !== null ? self::from($sender, $box) : null;

        return [
            'to' => $contact !== null ? self::address($answered, $contact) : null, 'subject' => self::subject($chat, $answered !== null), 'ready' => $sender !== null,
            'from' => $own ?? ($sender !== null ? self::usual($sender) : null), 'own' => $own !== null, 'public' => $box?->public_address,
            'others' => $answered !== null ? (MailRow::many(collect([$answered]))[$answered->id]['others'] ?? []) : [],
        ];
    }

    /**
     * Lo que se está escribiendo, como le va a llegar a la persona: el mismo correo que arma el envío, con su asunto.
     *
     * @return array{subject: string, html: string}
     */
    public static function draft(Workspace $workspace, Conversation $chat, string $text, string $userId, ?string $quoted = null): array
    {
        $answered = self::answered($chat, $quoted);
        $mail = ['mail' => ['signature' => MailSignatures::for($workspace, $userId, $text), 'quotes' => $answered?->id]];

        return ['subject' => self::subject($chat, $answered !== null), 'html' => MailHtml::page(MailLetter::whole($workspace, $mail, MailLetter::body($text), $text)['html'], images: false, marks: false)['html']];
    }

    /** El correo al que se responde: el que se eligió o el último que llegó. */
    private static function answered(Conversation $chat, ?string $quoted): ?Message
    {
        $theirs = fn () => Message::query()->where('conversation_id', $chat->id)->where('direction', 'in');

        return ($quoted !== null ? $theirs()->whereKey($quoted)->first() : null) ?? $theirs()->orderByDesc('id')->first();
    }

    /** A dónde escribió quien mandó ese correo; en un chat que empezó el equipo, el correo de la ficha. */
    private static function address(?Message $answered, Contact $contact): ?string
    {
        $written = ((array) $answered?->payload)['mail'] ?? null;
        $to = is_array($written) && is_string($written['from'] ?? null) ? $written['from'] : (string) $contact->email;

        return $to !== '' ? $to : null;
    }

    /** Siempre en un renglón: un salto de línea en un asunto abriría otra cabecera. */
    private static function subject(Conversation $chat, bool $answers): string
    {
        $subject = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', (string) ($chat->subject ?? __('tu correo'))));

        return ($answers ? 'Re: ' : '').$subject;
    }

    /** La dirección con la que envía siempre esa cuenta. */
    private static function usual(ChannelAccount $sender): ?string
    {
        $from = (string) ($sender->credential('from_email') ?? config('mail.from.address'));

        return $from !== '' ? $from : null;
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
        $mail = $answered !== null ? InboundEmail::of($answered) : null;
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
