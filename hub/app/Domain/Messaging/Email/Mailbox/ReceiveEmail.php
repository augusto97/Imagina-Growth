<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Email\Inbound\MailAddress;
use App\Domain\Messaging\Email\Inbound\MailHeaders;
use App\Domain\Messaging\Email\Inbound\MailKind;
use App\Domain\Messaging\Email\Inbound\MimeReader;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Pii\BlindIndex;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Llegó un correo a una dirección de la plataforma (0.96.0, docs/diseno/correo-que-entra.md §6). Lo llama quien lo recibe (Amazon o la otra
 * puerta), que ya comprobó que viene de ahí. Aquí solo se guarda: leerlo y decidir qué es se hace en la cola (`HandleInboundEmail`). Cuando
 * esto termina ya no se pierde, así que quien lo mandó puede borrar el suyo.
 */
final class ReceiveEmail
{
    /** Lo que deja pasar Amazon. */
    public const MAX_BYTES = 40 * 1024 * 1024;

    /** Las cabeceras de un correo caben aquí; lo demás no se lee al recibirlo. */
    private const HEAD = 256 * 1024;

    /**
     * @param  string  $raw  el correo entero, como llegó
     * @param  list<string>  $recipients  a qué direcciones llegó (el sobre, no lo que dice «Para»: un reenvío deja el del negocio)
     * @param  bool  $spam  quien lo recibió dice que es spam
     * @param  bool  $virus  y que trae un virus: no se guarda, solo que llegó
     * @return list<InboundEmail> uno por cada dirección de las nuestras; los que ya habían llegado, tal como están
     */
    public function accept(string $raw, array $recipients, bool $spam = false, bool $virus = false): array
    {
        if (strlen($raw) > self::MAX_BYTES) {
            return $this->tooLarge($raw, $recipients, strlen($raw));
        }
        if ($raw === '') {
            Log::warning('igr.mail.refused', ['bytes' => 0]);

            return [];
        }

        return $this->each($recipients, $raw, $raw, strlen($raw), $virus ? 'virus' : ($spam ? 'spam' : null));
    }

    /**
     * Uno que pesa más de lo que recibimos: el equipo sabe quién lo mandó y su asunto, y le puede pedir que lo mande más liviano. No se guarda.
     *
     * @param  string  $headers  sus cabeceras: con eso basta
     * @param  list<string>  $recipients
     * @param  string|null  $id  con qué se reconoce si llega otra vez, cuando las cabeceras no traen su `Message-ID`
     * @return list<InboundEmail>
     */
    public function tooLarge(string $headers, array $recipients, int $bytes, ?string $id = null): array
    {
        return $this->each($recipients, null, $headers, $bytes, 'too_large', $id);
    }

    /**
     * @param  list<string>  $recipients
     * @param  string|null  $raw  lo que se guarda
     * @return list<InboundEmail>
     */
    private function each(array $recipients, ?string $raw, string $from, int $bytes, ?string $reason, ?string $fallback = null): array
    {
        $head = substr($from, 0, self::HEAD);
        $id = trim((string) (MailHeaders::parse($head)->ids('message-id')[0] ?? ''));
        $key = hash('sha256', $id !== '' ? $id : ($fallback ?? $from));
        $out = [];
        foreach ($recipients as $recipient) {
            $box = Mailboxes::find($recipient);
            if ($box === null || isset($out[$box->id])) {
                continue;
            }
            $email = $this->one($box, $key, $raw, $head, $bytes, $reason);
            if ($email !== null) {
                $out[$box->id] = $email;
            }
        }

        return array_values($out);
    }

    private function one(InboundMailbox $box, string $key, ?string $raw, string $head, int $bytes, ?string $reason): ?InboundEmail
    {
        $workspace = Workspace::query()->find($box->workspace_id);
        $account = Mailboxes::account($box);
        if ($workspace === null || WorkspaceClosure::isClosed($workspace) || $account?->receives() !== true) {
            return null; // cerraron el negocio o quitaron la dirección
        }
        $known = fn (): ?InboundEmail => InboundEmail::withoutWorkspaceScope()->where('mailbox_id', $box->id)->where('mail_key', $key)->first();
        if (($email = $known()) !== null) {
            return $email;
        }
        $keep = $raw !== null && $reason !== 'virus';
        $email = new InboundEmail(['workspace_id' => $box->workspace_id, 'mailbox_id' => $box->id, 'mail_key' => $key, 'size' => $bytes, 'received_at' => now(), 'stored' => $keep,
            'state' => $reason !== null ? InboundEmail::OTHER : InboundEmail::RECEIVED, 'reason' => $reason]);
        $email->id = strtoupper((string) Str::ulid());
        if ($reason !== null) {
            $this->about($workspace, $email, $head);
        }
        if ($reason === 'spam' && MailSenders::expected($email)) {
            $email->state = InboundEmail::RECEIVED; // alguien dijo que los de esa dirección son un chat: se lee y se comprueba si es ella
        }
        if ($keep) {
            MailVault::put($email->workspace_id, $email->id, (string) $raw); // primero el correo: una fila sin él no serviría
        }
        try {
            $email->save();
        } catch (UniqueConstraintViolationException) {
            MailVault::forget($email->workspace_id, $email->id); // el mismo aviso llegó dos veces a la vez

            return $known();
        } catch (Throwable $e) {
            MailVault::forget($email->workspace_id, $email->id);

            throw $e;
        }
        InboundMailbox::withoutWorkspaceScope()->whereKey($box->id)->toBase()->update(['last_received_at' => now(), 'verified_at' => $box->verified_at ?? now()]);
        if ($email->state === InboundEmail::RECEIVED) {
            ReadInboundEmail::dispatch($email->workspace_id, $email->id);
        }
        if ($account->problem === ChannelFault::QUIET && self::forwarded($box, $head)) {
            MailIsBack::dispatch($box->workspace_id, $account->id);
        }

        return $email;
    }

    /** ¿Pasó por el correo del negocio? El código de Gmail o una prueba mandada directo a la dirección de la app no dicen que el reenvío funcione. */
    private static function forwarded(InboundMailbox $box, string $head): bool
    {
        $headers = MailHeaders::parse($head);

        return ! Mailboxes::cameDirect($box, array_map(fn (MailAddress $a): string => $a->email, [...MailAddress::all($headers->raw('to')), ...MailAddress::all($headers->raw('cc'))]));
    }

    /** Lo que se muestra de uno que no se lee: quién dice que lo mandó y el asunto. */
    private function about(Workspace $workspace, InboundEmail $email, string $head): void
    {
        $mail = MimeReader::read((preg_split('/\r?\n\r?\n/', $head, 2)[0] ?? '')."\r\n\r\n");
        $own = Mailboxes::own($workspace);
        $writer = $mail->writer($own);
        $email->forceFill(['kind' => MailKind::of($mail, $own)->value, 'subject' => $mail->subject, 'writer' => $writer !== null ? ['email' => $writer->email, 'name' => $writer->name] : null,
            'writer_bidx' => $writer !== null ? BlindIndex::email($workspace->id, $writer->email) : null,
            'envelope' => ['message_id' => $mail->messageId, 'references' => [], 'from' => $mail->from?->email, 'from_name' => $mail->from?->name, 'to' => [], 'cc' => []]]);
    }
}
