<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Support;

use App\Domain\BankNotices\Matching\Candidate;
use App\Domain\BankNotices\Matching\ExpectedPayment;
use App\Domain\BankNotices\Matching\PayerName;
use App\Domain\BankNotices\Matching\PaymentMatch;
use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Notices\BankPaymentNotice;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «Que se confirme solo» (0.96.0, docs/diseno/correo-que-entra.md §5). Nace apagado y lo prende quien administra el negocio, después de confirmar
 * bien diez seguidos de ese banco. Solo confirma lo que no deja ninguna duda; lo demás sigue esperando a una persona. Si alguien suelta uno que la
 * app había propuesto, se apaga y la cuenta empieza otra vez.
 */
final class AutoConfirm
{
    /** Cuántos seguidos hay que confirmar bien antes de ofrecerlo. */
    public const NEEDED = 10;

    /** El tope de fábrica: por encima lo mira una persona. */
    private const CAPS = ['COP' => '500000.00', 'MXN' => '2500.00', 'USD' => '150.00', 'VES' => '10000.00'];

    /** Horas desde que entró la plata: un aviso viejo que llega hoy lo mira una persona. */
    private const FRESH_HOURS = 48;

    private const KINDS = [ExpectedPayment::ORDER, ExpectedPayment::LINK, ExpectedPayment::BALANCE, ExpectedPayment::QUOTE];

    public static function cap(string $currency): string
    {
        return self::CAPS[strtoupper($currency)] ?? self::CAPS['USD'];
    }

    /** Cuántos van bien, seguidos: los que la app propuso y una persona confirmó tal cual. */
    public static function streak(BankNoticeSender $sender): int
    {
        return min(self::NEEDED, BankPayment::query()->where('workspace_id', $sender->workspace_id)->where('sender_id', $sender->id)->where('state', BankPayment::CONFIRMED)
            ->where('was_clear', true)->where('auto', false)->when($sender->streak_from !== null, fn ($q) => $q->where('resolved_at', '>', $sender->streak_from))->limit(self::NEEDED)->count());
    }

    /**
     * ¿Con este banco se puede? Si no firma a quién le escribe, alguien podría mandar un aviso de verdad que era de otra persona.
     *
     * @return 'ready'|'counting'|'unsigned'
     */
    public static function offer(BankNoticeSender $sender): string
    {
        return match (true) {
            ($sender->recipients ?? []) === [] => 'unsigned',
            $sender->auto_confirm || self::streak($sender) >= self::NEEDED => 'ready',
            default => 'counting',
        };
    }

    /** El que se confirma solo, o null si algo deja duda. */
    public static function clear(Workspace $workspace, BankPayment $payment, ?BankNoticeSender $sender, PaymentMatch $match): ?Candidate
    {
        $one = $match->proposed();
        $paidAt = $payment->paid_at;
        if ($sender === null || ! $sender->auto_confirm || $sender->auto_cap === null || $one === null || $paidAt === null || ! $payment->isOpen() || $payment->undone_at !== null) {
            return null;
        }
        $sure = $payment->to_proven && $payment->covers('date') && $payment->maybe_same_as === null
            && $payment->currency === strtoupper((string) ($workspace->currency ?: 'COP'))
            && (float) $payment->amount <= (float) $sender->auto_cap
            && abs($paidAt->diffInHours(now(), false)) <= self::FRESH_HOURS && abs($payment->sent_at->diffInHours(now(), false)) <= self::FRESH_HOURS
            // Uno solo, con el valor justo, a nombre de quien paga y sin nadie más que se parezca.
            && count($match->candidates) === 1 && $one->exact() && $one->name === PayerName::SAME
            && in_array($one->of->kind, self::KINDS, true) && ($one->of->kind !== ExpectedPayment::QUOTE || $one->of->agreed);

        return $sure && ! self::twin($payment) ? $one : null;
    }

    /** Llegó otro por lo mismo y todavía no se sabe de quién es: cualquiera de los dos puede ser el que se espera. */
    private static function twin(BankPayment $payment): bool
    {
        return BankPayment::query()->where('workspace_id', $payment->workspace_id)->where('state', BankPayment::OPEN)->whereKeyNot($payment->id)
            ->where('amount', $payment->amount)->where('currency', $payment->currency)->exists();
    }

    /**
     * La app se equivocó con uno: la cuenta empieza otra vez y, si lo que se corrigió ya estaba confirmado, deja de confirmar sola.
     */
    public static function corrected(Workspace $workspace, BankPayment $payment, bool $confirmed): void
    {
        $sender = $payment->sender_id !== null ? BankNoticeSender::query()->where('workspace_id', $workspace->id)->find($payment->sender_id) : null;
        if ($sender === null) {
            return;
        }
        $off = $confirmed && $sender->auto_confirm;
        $sender->forceFill(['streak_from' => now()] + ($off ? ['auto_confirm' => false, 'auto_off_reason' => 'undone', 'auto_off_at' => now()] : []))->save();
        if ($off) {
            BankPaymentNotice::autoOff($workspace, $sender, $payment);
        }
    }
}
