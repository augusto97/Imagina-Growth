<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Contacts\Support\EmailContact;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Email\Inbound\DkimCheck;
use App\Domain\Messaging\Email\Inbound\InboundMail;
use App\Domain\Messaging\Email\Inbound\MailAddress;
use App\Domain\Messaging\Email\Inbound\MailKind;
use App\Domain\Messaging\Email\Inbound\MailText;
use App\Domain\Messaging\Email\Inbound\MimeReader;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Inbound\InboundRetry;
use App\Domain\Messaging\Inbound\MailIn;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Qué se hace con cada correo que llega (0.96.0, docs/diseno/correo-que-entra.md §3). **El** lugar donde se decide:
 *
 * 1. Si alguna parte de la app lo esperaba (`MailTaker`), se lo queda.
 * 2. Si lo escribió una máquina (`MailKind`), el negocio mismo o no se sabe quién, va a «Otros correos», con el porqué.
 * 3. Si no, es un mensaje de una persona: va al chat de su hilo (`MailThread`), por el mismo camino que los demás (`InboundHandler`).
 *
 * «Este sí es un chat» (`asChat`) entra por aquí también, con la persona que se eligió. Se puede repetir: un correo no entra dos veces.
 */
final class HandleInboundEmail
{
    /** Lo que se guarda de un correo en el chat; entero queda en «Ver el correo original». */
    private const MAX_TEXT = 20000;

    /** Con tantos intentos fallidos, queda en «Otros correos» para que alguien lo mire. */
    public const MAX_ATTEMPTS = 6;

    /** @var list<MailTaker> */
    private readonly array $takers;

    public function __construct(private readonly CurrentWorkspace $current, private readonly DkimCheck $dkim, private readonly InboundHandler $inbound, Container $container)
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
     *
     * @throws InboundRetry otro proceso lo está leyendo
     */
    public function asChat(InboundEmail $email, ?MailAddress $writer = null): InboundEmail
    {
        return $this->run($email, function (Workspace $workspace, InboundMailbox $box, ChannelAccount $account, InboundMail $mail) use ($email, $writer): InboundEmail {
            $who = $writer ?? $mail->writer(Mailboxes::own($workspace)) ?? $mail->from;

            return $who === null ? $this->other($email, 'no_sender') : $this->chat($workspace, $account, $email, $mail, $who, forwarded: $writer !== null);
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
        foreach ($this->takers as $taker) {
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
        $kind = MailKind::of($mail, $own);
        if ($kind !== MailKind::Person) {
            return $this->other($email, $kind->value);
        }
        $writer = $mail->writer($own);
        if ($writer === null) {
            return $this->other($email, 'no_sender');
        }
        if (in_array($writer->email, $own, true) || in_array($writer->domain(), $own, true)) {
            // Lo mandó alguien del negocio. Si es el correo de un cliente reenviado a mano, se pregunta de quién es: eso se puede escribir a mano.
            return $this->other($email, MailText::forwarded($mail) !== null ? 'forwarded' : 'own');
        }
        if ($this->elsewhere($email, $mail)) {
            return $this->other($email, 'duplicate');
        }

        return $this->chat($workspace, $account, $email, $mail, $writer);
    }

    /** Quién lo escribió, qué asunto trae y quién lo firmó. */
    private function describe(Workspace $workspace, InboundEmail $email, InboundMail $mail, string $raw): void
    {
        $own = Mailboxes::own($workspace);
        $email->forceFill([
            'kind' => MailKind::of($mail, $own)->value,
            'signed_by' => $this->dkim->senderDomain($raw),
            'subject' => $mail->subject,
            'envelope' => ['message_id' => $mail->messageId, 'references' => array_slice($mail->references, -20), 'from' => $mail->from?->email,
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

    private function chat(Workspace $workspace, ChannelAccount $account, InboundEmail $email, InboundMail $mail, MailAddress $writer, bool $forwarded = false): InboundEmail
    {
        $this->wroteIt($workspace, $email, $writer);
        $contact = EmailContact::findOrCreate($workspace, $writer->email, $writer->name);
        $passed = $forwarded ? MailText::forwarded($mail) : null;
        $body = MailText::body($passed->text ?? $mail->text);
        $answered = MailThread::answered($workspace->id, $mail);
        $message = $this->inbound->handleEmail($account, $contact, new MailIn(
            in: new InboundMessage(from: '', providerMessageId: MailThread::id($mail->messageId, $email->mail_key), type: 'email',
                at: CarbonImmutable::instance($email->received_at), text: self::cut($body->text)),
            chat: MailThread::chat($account, $contact->id, $mail, $answered),
            thread: MailThread::key($mail, $email->mail_key),
            subject: $passed?->subject !== null ? InboundMail::bareSubject($passed->subject) : $mail->topic(),
            data: array_filter(['id' => $email->publicId(), 'from' => $writer->email, 'cc' => $this->copied($workspace, $mail, $writer), 'previous' => self::cut($body->previous), 'answers' => $answered?->id],
                fn (mixed $v): bool => $v !== null && $v !== []),
            files: fn (Message $m) => MailFiles::store($m, $mail),
        ));
        $email->forceFill(['state' => InboundEmail::CHAT, 'reason' => null, 'contact_id' => $message->contact_id, 'conversation_id' => $message->conversation_id, 'message_id' => $message->id, 'stored' => false]);
        $email->keepContent($mail->html, $mail->text);
        $email->save();
        MailVault::forget($email->workspace_id, $email->id);

        return $email;
    }

    private function other(InboundEmail $email, string $reason): InboundEmail
    {
        $email->forceFill(['state' => InboundEmail::OTHER, 'reason' => $reason])->save();

        return $email;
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
        $others = array_filter([...$mail->to, ...$mail->cc], fn (MailAddress $a): bool => $a->email !== $writer->email && ! in_array($a->email, $own, true) && ! in_array($a->domain(), $own, true));

        return array_slice(array_values(array_unique(array_map(fn (MailAddress $a): string => $a->email, $others))), 0, 30);
    }

    private static function cut(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : (mb_strlen($text) > self::MAX_TEXT ? mb_substr($text, 0, self::MAX_TEXT - 1).'…' : $text);
    }
}
