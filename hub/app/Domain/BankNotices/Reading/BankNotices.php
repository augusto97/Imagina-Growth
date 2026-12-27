<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Reading;

use App\Domain\BankNotices\Models\BankNoticePattern;
use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;

/**
 * Lee un aviso con lo que alguien enseñó de ese banco (0.96.0). Lo usan el que recibe el correo (`TakeBankNotice`) y quien enseña uno nuevo, que
 * vuelve a leer los que estaban esperando.
 */
final class BankNotices
{
    /** Dos avisos con la misma referencia y casi a la misma hora son el mismo. */
    private const SAME_MINUTES = 10;

    /**
     * Le pone al pago lo que dice el correo. No lo guarda.
     *
     * @return string|null `open`, `unread` o `ignore`; null si no es un aviso de un pago
     */
    public static function read(Workspace $workspace, BankPayment $payment, BankNoticeSender $sender, string $subject, string $text): ?string
    {
        $patterns = BankNoticePattern::query()->where('workspace_id', $workspace->id)->where('sender_id', $sender->id)->orderByDesc('last_read_at')->orderByDesc('id')->get();
        $found = [];
        foreach ($patterns->where('kind', BankNoticePattern::INCOME) as $pattern) {
            $read = NoticeReader::read($pattern->ways, $pattern->style, $workspace->currency, $subject, $text);
            if ($read !== null) {
                $found[] = [$pattern, $read];
            }
        }
        // Dos formas enseñadas que leen valores distintos: no se escoge.
        if ($found !== [] && count(array_unique(array_map(fn (array $f): string => $f[1]->amount.$f[1]->currency, $found))) === 1) {
            [$pattern, $read] = $found[0];
            if (($sender->recipients ?? []) !== [] && ! $payment->to_proven) {
                return self::unread($payment, BankPayment::RECIPIENT);
            }
            $pattern->forceFill(['times_read' => $pattern->times_read + 1, 'last_read_at' => now()])->save();
            self::fill($workspace, $payment, $read);

            return BankPayment::OPEN;
        }
        foreach ($found === [] ? $patterns->where('kind', BankNoticePattern::IGNORE) : [] as $pattern) {
            if (isset($pattern->ways[0]) && NoticeReader::ignores($pattern->ways[0], $subject, $text)) {
                $pattern->forceFill(['times_read' => $pattern->times_read + 1, 'last_read_at' => now()])->save();

                return BankNoticePattern::IGNORE;
            }
        }

        return $found !== [] || NoticeText::of($subject, $text)->soundsLikeIncome() ? self::unread($payment, $patterns->where('kind', BankNoticePattern::INCOME)->isEmpty() ? BankPayment::NEW : BankPayment::CHANGED) : null;
    }

    public static function fill(Workspace $workspace, BankPayment $payment, NoticeRead $read): void
    {
        $reference = self::reference($read->reference);
        $payment->forceFill([
            'state' => BankPayment::OPEN, 'reason' => null, 'amount' => $read->amount, 'currency' => $read->currency, 'payer' => $read->payer !== null ? mb_substr($read->payer, 0, 120) : null,
            'reference' => $reference, 'reference_bidx' => $reference !== null ? self::bidx($workspace->id, $reference) : null,
            'paid_at' => NoticeTime::read($read->time, $workspace->timezone, CarbonImmutable::instance($payment->sent_at)),
        ]);
        $payment->setAttribute('maybe_same_as', self::twin($payment)?->id);
    }

    /**
     * Otro aviso con el mismo valor que puede ser del mismo pago: el banco avisó dos veces, o alguien lo reenvió a mano. Con otra referencia u otro
     * nombre es otro pago.
     */
    private static function twin(BankPayment $payment): ?BankPayment
    {
        $at = CarbonImmutable::instance($payment->paid_at ?? $payment->sent_at);

        return BankPayment::query()->where('workspace_id', $payment->workspace_id)->where('id', '!=', $payment->id ?? '')->where('domain', $payment->domain)
            ->whereIn('state', [BankPayment::OPEN, BankPayment::CONFIRMED, BankPayment::DISMISSED])->where('amount', $payment->amount)->where('currency', $payment->currency)
            ->whereBetween('paid_at', [$at->subDays(3), $at->addDays(3)])->orderBy('id')->limit(50)->get()
            ->first(function (BankPayment $other) use ($payment, $at): bool {
                if ($other->reference_bidx !== null && $payment->reference_bidx !== null) {
                    return $other->reference_bidx === $payment->reference_bidx;
                }

                return $other->payer === $payment->payer && abs($at->diffInMinutes($other->paid_at, false)) <= self::SAME_MINUTES;
            });
    }

    /** ¿Es sin duda el mismo pago de otro aviso? La misma referencia, el mismo valor y a la misma hora: cuenta una vez y no se pregunta. */
    public static function repeats(BankPayment $payment): bool
    {
        $twin = $payment->maybe_same_as !== null ? BankPayment::query()->where('workspace_id', $payment->workspace_id)->find($payment->maybe_same_as) : null;

        return $twin !== null && $payment->reference_bidx !== null && $twin->reference_bidx === $payment->reference_bidx && $twin->payer === $payment->payer
            && $payment->paid_at !== null && abs($payment->paid_at->diffInMinutes($twin->paid_at, false)) <= self::SAME_MINUTES;
    }

    /** El asunto, solo si el banco también lo firmó. */
    public static function subject(BankPayment $payment, InboundEmail $email): string
    {
        return $payment->covers('subject') ? (string) $email->subject : '';
    }

    public static function bidx(string $workspaceId, string $reference): string
    {
        return BlindIndex::value($workspaceId, 'bank_reference', strtoupper((string) preg_replace('/[^\p{L}\d]/u', '', $reference)));
    }

    private static function reference(?string $said): ?string
    {
        $clean = trim((string) $said, " \t*#.:-");

        return preg_match('/\d{3}/', $clean) === 1 ? mb_substr($clean, 0, 60) : null;
    }

    private static function unread(BankPayment $payment, string $why): string
    {
        $payment->forceFill(['state' => BankPayment::UNREAD, 'reason' => $why]);

        return BankPayment::UNREAD;
    }
}
