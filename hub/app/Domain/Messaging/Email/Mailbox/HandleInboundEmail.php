<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\EmailContact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Email\Inbound\DkimCheck;
use App\Domain\Messaging\Email\Inbound\InboundMail;
use App\Domain\Messaging\Email\Inbound\MailAddress;
use App\Domain\Messaging\Email\Inbound\MailAttachment;
use App\Domain\Messaging\Email\Inbound\MailBody;
use App\Domain\Messaging\Email\Inbound\MailKind;
use App\Domain\Messaging\Email\Inbound\MailText;
use App\Domain\Messaging\Email\Inbound\MimeReader;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Inbound\InboundRetry;
use App\Domain\Messaging\Inbound\MailIn;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Models\InboundMailSender;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\UnsubscribeService;
use App\Domain\Messaging\Support\OptOutWords;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Qué se hace con cada correo que llega (0.96.0, docs/diseno/correo-que-entra.md §3). **El** lugar donde se decide:
 *
 * 1. Si alguna parte de la app lo esperaba (`MailTaker`), se lo queda.
 * 2. Si lo escribió una máquina (`MailKind`), el negocio mismo o no se sabe quién, va a «Otros correos», con el porqué. También el de quien ya mandó
 *    demasiados en la última hora.
 * 3. Si no, es un mensaje de una persona: va al chat de su hilo (`MailThread`), por el mismo camino que los demás (`InboundHandler`).
 *
 * Lo que alguien del equipo dijo de una dirección (`MailSenders`) manda sobre lo que se adivina. «Este sí es un chat» (`asChat`) entra por aquí
 * también, con la persona que se eligió. A lo que entra así no le contesta nada solo. Se puede repetir: un correo no entra dos veces.
 */
final class HandleInboundEmail
{
    /** Lo que se guarda de un correo en el chat; entero queda en «Ver el correo original». */
    private const MAX_TEXT = 20000;

    /** Con tantos intentos fallidos, queda en «Otros correos» para que alguien lo mire. */
    public const MAX_ATTEMPTS = 6;

    /**
     * La línea del chat (`ConversationEvent`). `data.state`: `in`, alguien lo trajo de «Otros correos»; `out`, «No es un chat»; `held`, esta persona
     * mandó más de `limit` en una hora y los demás quedaron allá.
     */
    public const EVENT = 'other_mail';

    /** @var list<MailTaker> */
    private readonly array $takers;

    public function __construct(private readonly CurrentWorkspace $current, private readonly DkimCheck $dkim, private readonly InboundHandler $inbound,
        private readonly UnsubscribeService $unsubscribe, Container $container)
    {
        $this->takers = array_values(iterator_to_array($container->tagged(MailTaker::TAG), false));
    }

    /** @throws InboundRetry otro proceso lo está leyendo */
    public function handle(InboundEmail $email): InboundEmail
    {
        return $this->run($email, fn (Workspace $w, InboundMailbox $b, ChannelAccount $a, InboundMail $mail): InboundEmail => $this->sort($w, $b, $a, $email, $mail));
    }

    /**
     * «Este sí es un chat»: el que quedó en «Otros correos» pasa al chat de quien lo escribió.
     *
     * @param  MailAddress|null  $writer  de quién es, si lo reenvió alguien del negocio; sin esto, de quien lo mandó
     * @param  string|null  $by  quién lo dijo, para la historia del chat
     *
     * @throws InboundRetry otro proceso lo está leyendo
     */
    public function asChat(InboundEmail $email, ?MailAddress $writer = null, ?string $by = null): InboundEmail
    {
        return $this->run($email, function (Workspace $workspace, InboundMailbox $box, ChannelAccount $account, InboundMail $mail) use ($email, $writer, $by): InboundEmail {
            $who = $writer ?? $mail->writer(Mailboxes::own($workspace)) ?? $mail->from;
            if ($who === null) {
                return $this->other($email, 'no_sender', $mail);
            }
            $done = $this->chat($workspace, $account, $email, $mail, $who, $email->reason ?? $email->kind, forwarded: $writer !== null);
            if ($by !== null && $done->conversation_id !== null) {
                ConversationEvent::record($workspace->id, $done->conversation_id, self::EVENT, $by, ['state' => 'in']);
            }

            return $done;
        });
    }

    /** @param  callable(Workspace, InboundMailbox, ChannelAccount, InboundMail): InboundEmail  $do */
    private function run(InboundEmail $email, callable $do): InboundEmail
    {
        $workspace = Workspace::query()->findOrFail($email->workspace_id);
        $lock = Cache::lock(RedisKey::for($workspace->id, 'mail:'.$email->id), 180);
        if (! $lock->get()) {
            throw new InboundRetry('Otro proceso está leyendo este correo.');
        }
        try {
            return $this->current->run($workspace, function () use ($workspace, $email, $do): InboundEmail {
                $email->refresh();
                if ($email->state === InboundEmail::CHAT) {
                    return $email;
                }
                InboundEmail::query()->whereKey($email->id)->toBase()->increment('attempts', 1, ['updated_at' => now()]);
                $box = InboundMailbox::query()->find($email->mailbox_id);
                $account = $box !== null ? Mailboxes::account($box) : null;
                $raw = $email->stored ? MailVault::read($workspace->id, $email->id) : null;
                if ($box === null || $account === null || $raw === null) {
                    Log::warning('igr.mail.gone', ['email' => $email->publicId(), 'raw' => $raw !== null]);

                    return $this->other($email, 'unreadable');
                }
                $mail = MimeReader::read($raw);
                $this->describe($workspace, $email, $mail, $raw);

                return $do($workspace, $box, $account, $mail);
            });
        } finally {
            $lock->release();
        }
    }

    private function sort(Workspace $workspace, InboundMailbox $box, ChannelAccount $account, InboundEmail $email, InboundMail $mail): InboundEmail
    {
        $spam = $email->reason === 'spam'; // llegó como spam, de una dirección que alguien dejó pasar (`ReceiveEmail`)
        foreach ($spam ? [] : $this->takers as $taker) {
            $reason = $taker->take($workspace, $box, $email, $mail);
            if ($reason !== null) {
                $email->forceFill(['state' => InboundEmail::TAKEN, 'reason' => mb_substr($reason, 0, 40)])->save();

                return $email;
            }
        }
        if ($box->confirmation !== null && ! Mailboxes::cameDirect($box, array_map(fn (MailAddress $a): string => $a->email, [...$mail->to, ...$mail->cc]))) {
            GmailConfirmation::forget($box); // ya se está reenviando: el código sobra
        }
        $own = Mailboxes::own($workspace);
        $said = MailSenders::of($email);
        $expected = $said?->goes_to === InboundMailSender::CHAT;
        if ($spam && ! ($expected && $email->senderProven())) {
            return $this->other($email, 'spam'); // cualquiera puede poner esa dirección: solo pasa con la firma de su dominio
        }
        $kind = MailKind::of($mail, $own);
        if ($kind !== MailKind::Person && (! $expected || $kind === MailKind::Bounce)) {
            return $this->other($email, $kind->value, $mail);
        }
        $writer = $mail->writer($own);
        if ($writer === null) {
            return $this->other($email, 'no_sender', $mail);
        }
        if (Mailboxes::isOwn($writer->email, $own) || (MailText::forwarded($mail) !== null && self::teammate($workspace, $writer))) {
            // Lo mandó alguien del negocio, o lo reenvió desde su correo personal. Si es el de un cliente, se pregunta de quién es: eso se puede
            // escribir a mano.
            $passed = MailText::forwarded($mail, $own)?->from;

            return $this->other($email, $passed !== null ? 'forwarded' : 'own', $mail, $passed);
        }
        if ($said?->goes_to === InboundMailSender::OTHER && ! $this->answersSince($workspace, $mail, $said)) {
            $this->obeyOptOut($workspace, $mail, $writer);

            return $this->other($email, 'not_chat', $mail);
        }
        if ($this->elsewhere($email, $mail)) {
            return $this->other($email, 'duplicate');
        }
        if ($this->tooMany($email)) {
            $this->obeyOptOut($workspace, $mail, $writer);
            $this->sayHeld($workspace, $account, $writer);

            return $this->other($email, 'too_many', $mail);
        }

        return $this->chat($workspace, $account, $email, $mail, $writer, $spam ? 'spam' : ($kind !== MailKind::Person ? $kind->value : null));
    }

    /** Quién lo escribió, qué asunto trae y quién lo firmó. */
    private function describe(Workspace $workspace, InboundEmail $email, InboundMail $mail, string $raw): void
    {
        $own = Mailboxes::own($workspace);
        $email->forceFill([
            'kind' => MailKind::of($mail, $own)->value,
            'signed_by' => $this->dkim->senderDomain($raw),
            'subject' => $mail->subject,
            'envelope' => ['message_id' => $mail->messageId, 'references' => array_slice($mail->references, -20), 'from' => $mail->from?->email, 'from_name' => $mail->from?->name,
                'to' => array_map(fn (MailAddress $a): string => $a->email, $mail->to), 'cc' => array_map(fn (MailAddress $a): string => $a->email, $mail->cc)],
        ]);
        $this->wroteIt($workspace, $email, $mail->writer($own));
        $email->save();
    }

    private function wroteIt(Workspace $workspace, InboundEmail $email, ?MailAddress $writer): void
    {
        $email->forceFill(['writer' => $writer !== null ? ['email' => $writer->email, 'name' => $writer->name] : null,
            'writer_bidx' => $writer !== null ? BlindIndex::email($workspace->id, $writer->email) : null]);
    }

    /**
     * @param  string|null  $other  por qué no habría sido un chat (`InboundEmail::REASONS`), si lo es porque alguien lo dijo: a ese no le contesta la IA
     *                              ni una automatización
     */
    private function chat(Workspace $workspace, ChannelAccount $account, InboundEmail $email, InboundMail $mail, MailAddress $writer, ?string $other = null, bool $forwarded = false): InboundEmail
    {
        $this->wroteIt($workspace, $email, $writer);
        $email->save(); // antes de entrar al chat: lo que mira de quién es (`InboundEmail::provenFor`) corre mientras entra
        // Quien ya estaba en la conversación de otra persona se lee ahí (`MailThread::joined`), sin abrirle un contacto.
        $mine = EmailContact::find($workspace, $writer->email);
        $answered = MailThread::answered($workspace->id, $mail);
        $chat = $mine !== null ? MailThread::chat($account, $mine->id, $mail, $answered) : null;
        $joined = $chat === null && ! $forwarded ? MailThread::joined($account, $mail, $writer->email) : null;
        $contact = $joined !== null ? Contact::query()->find($joined->contact_id) : null;
        if ($contact === null) {
            [$joined, $contact] = [null, EmailContact::findOrCreate($workspace, $writer->email, $writer->name)];
        }
        $passed = $forwarded ? MailText::forwarded($mail, Mailboxes::own($workspace)) : null;
        $body = MailText::body($passed->text ?? $mail->text);
        if ($joined !== null) {
            $this->obeyOptOut($workspace, $mail, $writer); // lo pide quien escribe, no la persona del chat
        }
        $message = $this->inbound->handleEmail($account, $contact, new MailIn(
            in: new InboundMessage(from: '', providerMessageId: MailThread::id($mail->messageId, $email->mail_key), type: 'email',
                at: CarbonImmutable::instance($email->received_at), text: self::cut($body->text)),
            chat: $joined ?? $chat,
            thread: MailThread::key($mail, $email->mail_key),
            subject: $passed?->subject !== null ? InboundMail::bareSubject($passed->subject) : $mail->topic(),
            data: array_filter(['id' => $email->publicId(), 'from' => $writer->email, 'name' => $writer->name, 'guest' => $joined !== null ? true : null, 'to' => self::people($mail->to), 'copy' => self::people($mail->cc),
                'cc' => $this->copied($workspace, $mail, $writer), 'previous' => self::cut($body->previous), 'signature' => self::cut($body->signature), 'answers' => $answered?->id,
                'only' => self::only($mail, $body), 'files' => MailFiles::names($mail),
                'other' => $other, 'passed_by' => $forwarded && $mail->from !== null ? ['email' => $mail->from->email, 'name' => $mail->from->name] : null],
                fn (mixed $v): bool => $v !== null && $v !== []),
            files: fn (Message $m) => MailFiles::store($m, $mail),
            noAi: $other !== null,
        ));
        $email->forceFill(['state' => InboundEmail::CHAT, 'reason' => null, 'contact_id' => $message->contact_id, 'conversation_id' => $message->conversation_id, 'message_id' => $message->id, 'stored' => false]);
        $email->keepContent($mail->html, $mail->text);
        $email->save();
        MailVault::forget($email->workspace_id, $email->id);

        return $email;
    }

    /**
     * @param  InboundMail|null  $mail  para guardar lo que decía, y leerlo sin abrir el correo; sin esto, solo quién y el asunto
     * @param  MailAddress|null  $passed  de quién dice ser el que reenvió alguien del negocio
     */
    private function other(InboundEmail $email, string $reason, ?InboundMail $mail = null, ?MailAddress $passed = null): InboundEmail
    {
        $email->forceFill(['state' => InboundEmail::OTHER, 'reason' => $reason]);
        if ($mail !== null) {
            $email->forceFill(['envelope' => ['files' => count(array_filter($mail->attachments, fn (MailAttachment $a): bool => ! $a->inline)), 'access' => MailAccess::brings($mail->subject, $mail->text),
                'passed' => $passed !== null ? ['email' => $passed->email, 'name' => $passed->name] : null] + (array) $email->envelope]);
            $email->keepContent(null, (string) self::cut($mail->text));
        }
        $email->save();

        return $email;
    }

    /** ¿Es alguien del equipo escribiendo desde su correo personal? */
    private static function teammate(Workspace $workspace, MailAddress $writer): bool
    {
        return DB::table('workspace_user')->join('users', 'users.id', '=', 'workspace_user.user_id')->where('workspace_user.workspace_id', $workspace->id)->where('users.email', $writer->email)->exists();
    }

    /** «No es un chat», pero contesta algo que se le escribió después de decirlo: esa respuesta sí se espera. */
    private function answersSince(Workspace $workspace, InboundMail $mail, InboundMailSender $said): bool
    {
        return MailThread::answered($workspace->id, $mail)?->created_at?->greaterThan($said->updated_at) === true;
    }

    /** Quien pide no recibir más se atiende aunque lo suyo no entre a un chat (docs/cumplimiento.md §5.1). */
    private function obeyOptOut(Workspace $workspace, InboundMail $mail, MailAddress $writer): void
    {
        $contact = OptOutWords::clear(MailText::body($mail->text)->text) !== null ? EmailContact::find($workspace, $writer->email) : null;
        if ($contact !== null) {
            $this->unsubscribe->unsubscribe($workspace, $contact->id, Channel::Email->value, 'channel', 'keyword', null);
        }
    }

    /**
     * ¿Ya mandó demasiados en la última hora? Cuenta también lo que contestó una máquina: así paran dos que se contestan solas. No cuenta lo que
     * llegó como spam: cualquiera podría gastarle el cupo a un cliente con su dirección.
     */
    private function tooMany(InboundEmail $email): bool
    {
        $before = InboundEmail::query()->where('writer_bidx', $email->writer_bidx)->where('state', '!=', InboundEmail::TAKEN)->where(fn ($q) => $q->whereNull('reason')->orWhereNotIn('reason', ['duplicate', 'spam', 'virus']))
            ->where('received_at', '>', $email->received_at->toImmutable()->subHour())
            ->where(fn ($q) => $q->where('received_at', '<', $email->received_at)->orWhere(fn ($q) => $q->where('received_at', $email->received_at)->where('id', '<', $email->id)))
            ->count();

        return $before >= max(1, (int) config('igr-messaging.inbound_mail.per_hour'));
    }

    /** El chat de esa persona lo dice, una vez por hora: si no, el equipo creería que dejó de escribir. */
    private function sayHeld(Workspace $workspace, ChannelAccount $account, MailAddress $writer): void
    {
        $contact = EmailContact::find($workspace, $writer->email);
        $chat = $contact !== null ? Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->orderByDesc('last_message_at')->orderByDesc('id')->first() : null;
        if ($chat === null || ! Cache::add(RedisKey::for($workspace->id, 'mail:held:'.$chat->id), 1, 3600)) {
            return;
        }
        ConversationEvent::record($workspace->id, $chat->id, self::EVENT, 'system', ['state' => 'held', 'limit' => (int) config('igr-messaging.inbound_mail.per_hour')]);
        event(new InboxUpdated($workspace->id, $chat->publicId(), 'status', $chat->assignee_id));
    }

    /** ¿Ya está en el chat de otra dirección del negocio? Quien escribe a ventas@ con copia a soporte@ mandó un solo correo. */
    private function elsewhere(InboundEmail $email, InboundMail $mail): bool
    {
        return $mail->messageId !== null && InboundEmail::query()->where('mail_key', $email->mail_key)->whereKeyNot($email->id)
            ->whereIn('mailbox_id', InboundMailbox::query()->select('id'))->where('state', InboundEmail::CHAT)->exists();
    }

    /** @return list<string> a quién más le llegó, sin las direcciones del negocio: a ellas se les puede mandar copia al responder */
    private function copied(Workspace $workspace, InboundMail $mail, MailAddress $writer): array
    {
        $own = Mailboxes::own($workspace);
        $others = array_filter([...$mail->to, ...$mail->cc], fn (MailAddress $a): bool => $a->email !== $writer->email && ! Mailboxes::isOwn($a->email, $own));

        return array_slice(array_values(array_unique(array_map(fn (MailAddress $a): string => $a->email, $others))), 0, 30);
    }

    /**
     * Quién venía en «Para» y en «Copia», como lo escribió quien lo mandó.
     *
     * @param  list<MailAddress>  $people
     * @return list<array{email: string, name?: string}>
     */
    private static function people(array $people): array
    {
        return array_map(fn (MailAddress $a): array => ['email' => $a->email] + ($a->name !== null ? ['name' => mb_substr($a->name, 0, 120)] : []), array_slice($people, 0, 30));
    }

    /** Un correo sin nada escrito: `image` si es una imagen (hay que verlo como venía) o `empty`. Null si dice algo o solo trae archivos. */
    private static function only(InboundMail $mail, MailBody $body): ?string
    {
        return match (true) {
            trim($body->text) !== '' => null,
            preg_match('/<img\b/i', (string) $mail->html) === 1 => 'image',
            array_filter($mail->attachments, fn (MailAttachment $a): bool => ! $a->inline) !== [] => null,
            default => 'empty',
        };
    }

    private static function cut(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : (mb_strlen($text) > self::MAX_TEXT ? mb_substr($text, 0, self::MAX_TEXT - 1).'…' : $text);
    }
}
