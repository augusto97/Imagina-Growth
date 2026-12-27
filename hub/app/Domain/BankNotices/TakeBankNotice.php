<?php

declare(strict_types=1);

namespace App\Domain\BankNotices;

use App\Domain\BankNotices\Jobs\LookAtBankPayment;
use App\Domain\BankNotices\Models\BankNoticePattern;
use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Reading\BankNotices;
use App\Domain\BankNotices\Reading\NoticeText;
use App\Domain\Messaging\Email\Inbound\DkimCheck;
use App\Domain\Messaging\Email\Inbound\InboundMail;
use App\Domain\Messaging\Email\Inbound\MailAddress;
use App\Domain\Messaging\Email\Inbound\MailKind;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\MailTaker;
use App\Domain\Messaging\Email\Mailbox\MailVault;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Se queda con los avisos de pago del banco (0.96.0, docs/diseno/correo-que-entra.md §5), solo en las direcciones donde el negocio dijo que llegan.
 *
 * **Es dinero: sin la firma comprobada del banco no se usa nada.** Cualquiera puede poner «Banco» como remitente. Lo que dice ser de un banco que
 * ya se conoce y no trae su firma se muestra como «no se pudo comprobar», sin valor ni propuesta. De los demás correos se queda con el que sin duda
 * habla de plata que entró, para que alguien lo enseñe; el resto sigue su camino de siempre.
 */
final class TakeBankNotice implements MailTaker
{
    /** Con qué nombre queda el correo en `inbound_emails.reason`. */
    public const REASON = 'bank_notice';

    /** No era de plata que entró: no queda nada guardado. */
    public const IGNORED = 'bank_ignored';

    /** Cuántos sin leer o sin comprobar se dejan esperando: con más, alguien está llenando el buzón. */
    private const WAITING_MAX = 30;

    public function __construct(private readonly DkimCheck $dkim) {}

    public function take(Workspace $workspace, InboundMailbox $box, InboundEmail $email, InboundMail $mail): ?string
    {
        if (! $box->bank_notices || $mail->from === null) {
            return null;
        }
        if (BankPayment::query()->where('workspace_id', $workspace->id)->where('mail_key', $email->mail_key)->exists()) {
            return $this->kept($workspace, $email, $mail); // el mismo correo otra vez, o por otra de sus direcciones
        }
        $from = $mail->from->domain();
        $signed = $email->signed_by;
        $senders = BankNoticeSender::query()->where('workspace_id', $workspace->id)->get()->keyBy('domain');
        $sender = $signed !== null ? $senders->get($signed) : null;
        if (self::free($signed ?? $from) || self::ownsIt($workspace, $from)) {
            return null; // ningún banco escribe desde un correo gratuito
        }
        $covers = $signed !== null ? array_values(array_intersect(['subject', 'to', 'date'], $this->dkim->covered((string) MailVault::read($workspace->id, $email->id), $signed))) : [];
        $to = array_map(fn (MailAddress $a): string => BlindIndex::normalizeEmail($a->email), $mail->to);
        $sent = in_array('date', $covers, true) ? $mail->date : null;
        $received = CarbonImmutable::instance($email->received_at);
        $payment = new BankPayment([
            'workspace_id' => $workspace->id, 'sender_id' => $sender?->id, 'inbound_email_id' => $email->id, 'mail_key' => $email->mail_key, 'domain' => mb_substr($signed ?? $from, 0, 190),
            'covers' => implode(',', $covers), 'to_proven' => in_array('to', $covers, true) && array_intersect($to, $sender->recipients ?? []) !== [],
            'sent_at' => $sent !== null && $sent->lt($received) ? $sent : $received,
        ]);
        $subject = BankNotices::subject($payment, $email);
        $state = match (true) {
            $signed === null => $this->unproven($payment, array_values($senders->pluck('domain')->all()), $from, $email, $mail),
            $sender !== null => BankNotices::read($workspace, $payment, $sender, $subject, $mail->text),
            default => $this->unknown($payment, $email, $subject, $mail->text),
        };
        if ($state === null) {
            return null;
        }
        if ($state === BankNoticePattern::IGNORE || ($state === BankPayment::OPEN && BankNotices::repeats($payment))) {
            $this->forget($workspace, $email);

            return self::IGNORED;
        }
        if ($state !== BankPayment::OPEN && BankPayment::query()->where('workspace_id', $workspace->id)->where('state', $state)->count() >= self::WAITING_MAX) {
            return null;
        }
        try {
            $payment->save();
        } catch (UniqueConstraintViolationException) {
            return $this->kept($workspace, $email, $mail); // llegó a la vez a dos direcciones
        }
        DB::afterCommit(fn () => LookAtBankPayment::dispatch($workspace->id, $payment->id));

        return $this->kept($workspace, $email, $mail);
    }

    /** ¿Es de un dominio gratuito, donde cualquiera abre una cuenta? */
    public static function free(string $domain): bool
    {
        return in_array($domain, LeadDefaults::FREE_EMAIL_DOMAINS, true);
    }

    /**
     * Sin firma: solo interesa si dice ser de un banco que ya se enseñó, o si parece el primero de uno.
     *
     * @param  list<string>  $known
     */
    private function unproven(BankPayment $payment, array $known, string $from, InboundEmail $email, InboundMail $mail): ?string
    {
        $claims = array_filter($known, fn (string $d): bool => $from === $d || str_ends_with($from, '.'.$d) || str_ends_with($d, '.'.$from)) !== [];
        if (! $claims && ! $this->looksLikeOne($email, $mail->subject, $mail->text)) {
            return null;
        }
        $payment->setAttribute('state', BankPayment::UNPROVEN);

        return BankPayment::UNPROVEN;
    }

    private function unknown(BankPayment $payment, InboundEmail $email, string $subject, string $text): ?string
    {
        if (! $this->looksLikeOne($email, $subject, $text)) {
            return null;
        }
        $payment->forceFill(['state' => BankPayment::UNREAD, 'reason' => BankPayment::NEW]);

        return BankPayment::UNREAD;
    }

    /** Lo mandó un sistema, o está escrito como lo escribiría un banco, y dice que entró plata y cuánta. Un cliente que cuenta que ya pagó es un chat. */
    private function looksLikeOne(InboundEmail $email, string $subject, string $text): bool
    {
        $notice = NoticeText::of($subject, $text);

        return $notice->soundsLikeIncome() && ($email->kind !== MailKind::Person->value || $notice->soundsLikeBank());
    }

    /** Lo que mandan los sistemas del mismo negocio («Tienes un pedido nuevo») no es de un banco. */
    private static function ownsIt(Workspace $workspace, string $domain): bool
    {
        return in_array($domain, Mailboxes::own($workspace), true);
    }

    /** Solo el texto, cifrado: para enseñarlo y para que alguien compruebe de dónde salió. */
    private function kept(Workspace $workspace, InboundEmail $email, InboundMail $mail): string
    {
        $email->keepContent(null, $mail->text);
        $email->forceFill(['state' => InboundEmail::TAKEN, 'reason' => self::REASON, 'stored' => false])->save();
        MailVault::forget($workspace->id, $email->id);

        return self::REASON;
    }

    private function forget(Workspace $workspace, InboundEmail $email): void
    {
        $email->forceFill(['state' => InboundEmail::TAKEN, 'reason' => self::IGNORED, 'subject' => null, 'envelope' => null, 'writer' => null, 'writer_bidx' => null, 'content' => null, 'stored' => false])->save();
        MailVault::forget($workspace->id, $email->id);
    }
}
