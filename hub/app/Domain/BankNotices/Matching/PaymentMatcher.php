<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Matching;

use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Reading\BankNotices;
use App\Domain\Contacts\Models\Contact;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;

/**
 * De quién es un pago que avisó el banco (0.96.0, docs/diseno/correo-que-entra.md §5): lo cruza con lo que espera pago por el valor, el nombre y el
 * comprobante que mandó por el chat, y dice por qué. **Nunca decide entre dos que pueden ser:** eso lo escoge una persona.
 */
final class PaymentMatcher
{
    /** Cuántos se muestran. */
    private const SHOWN = 6;

    /** Alguien puede pagar un rato antes de que quede el pedido o el enlace («ya te transferí»). */
    private const EARLY_HOURS = 2;

    /** Hasta cuánto de más o de menos se considera «el mismo pago con otro valor»: la quinta parte. Una parte de lo que debe siempre se muestra. */
    private const NEAR = 0.2;

    public function __construct(private readonly ExpectedPayments $expected) {}

    public static function for(string $workspaceId, BankPayment ...$payments): self
    {
        return new self(ExpectedPayments::load($workspaceId, array_values($payments)));
    }

    /** ¿Hay un pago sin confirmar por lo mismo que dice un comprobante que mandó esta persona? */
    public static function arrivedFrom(Contact $contact): bool
    {
        $open = BankPayment::query()->where('workspace_id', $contact->workspace_id)->where('state', BankPayment::OPEN)->where('sent_at', '>=', now()->subDays(ExpectedPayments::RECEIPT_DAYS + 1))->limit(60)->get();
        $matcher = $open->isEmpty() ? null : self::for($contact->workspace_id, ...$open->all());

        return $matcher !== null && $open->contains(fn (BankPayment $p): bool => array_filter($matcher->match($p)->candidates, fn (Candidate $c): bool => $c->of->contactId === $contact->id && $c->receipt !== null) !== []);
    }

    /** Cómo se llama la persona de algo que espera un pago. */
    public function name(ExpectedPayment $of): ?string
    {
        $name = $this->expected->names[(string) $of->contactId] ?? '';

        return $name !== '' ? $name : null;
    }

    public function match(BankPayment $payment): PaymentMatch
    {
        if ($payment->amount === null || $payment->currency === null) {
            return new PaymentMatch(PaymentMatch::NONE, []);
        }
        $at = CarbonImmutable::instance($payment->paid_at ?? $payment->sent_at);
        $found = [];
        foreach ($this->expected->items as $item) {
            $candidate = $this->candidate($payment, $item, $at);
            if ($candidate !== null) {
                $found[] = $candidate;
            }
        }
        // Una persona con un pedido pendiente no necesita aparecer otra vez por su venta abierta.
        $asked = array_filter(array_map(fn (Candidate $c): ?string => $c->exact() ? $c->of->contactId : null, $found));
        $found = array_values(array_filter($found, fn (Candidate $c): bool => ! in_array($c->of->kind, [ExpectedPayment::LEAD, ExpectedPayment::CONTACT], true) || ! in_array($c->of->contactId, $asked, true)));
        usort($found, fn (Candidate $a, Candidate $b): int => [$b->rank(), $b->of->since?->getTimestamp() ?? 0] <=> [$a->rank(), $a->of->since?->getTimestamp() ?? 0]);
        $shown = array_slice($found, 0, self::SHOWN);
        $exact = array_values(array_filter($found, fn (Candidate $c): bool => $c->exact()));
        $one = self::one($exact);
        // Quien paga se llama como otra persona que también debe algo, por un valor parecido: hay duda.
        $namesake = $one !== null && ! $one->backed() && array_filter($found, fn (Candidate $c): bool => $c !== $one && $c->backed()) !== [];
        if ($one !== null && ! $namesake) {
            return new PaymentMatch(PaymentMatch::ONE, [$one, ...array_values(array_filter($shown, fn (Candidate $c): bool => $c !== $one))]);
        }

        return new PaymentMatch($exact === [] ? PaymentMatch::NONE : PaymentMatch::SEVERAL, $shown);
    }

    /**
     * ¿Hay uno solo? El único que espera ese valor o, si lo esperan varios, el único que tiene algo más a su favor. El comprobante con la misma
     * referencia manda sobre el nombre: una persona paga lo de otra.
     *
     * @param  list<Candidate>  $exact
     */
    private static function one(array $exact): ?Candidate
    {
        if (count($exact) < 2) {
            return $exact[0] ?? null;
        }
        $referenced = array_values(array_filter($exact, fn (Candidate $c): bool => $c->receipt === 'reference'));
        if ($referenced !== []) {
            return count($referenced) === 1 ? $referenced[0] : null;
        }
        $backed = array_values(array_filter($exact, fn (Candidate $c): bool => $c->backed()));
        // Si a otro no se le conoce el nombre, no se puede descartar.
        $unknown = array_filter($exact, fn (Candidate $c): bool => $c->receipt === null && $c->name === PayerName::UNKNOWN);

        return count($backed) === 1 && $unknown === [] ? $backed[0] : null;
    }

    private function candidate(BankPayment $payment, ExpectedPayment $item, CarbonImmutable $at): ?Candidate
    {
        if ($item->currency !== $payment->currency || ($item->since !== null && $item->since->subHours(self::EARLY_HOURS)->gt($at))) {
            return null;
        }
        $amount = (string) $payment->amount;
        $name = PayerName::compare($payment->payer, $this->expected->names[(string) $item->contactId] ?? null);
        $receipt = $this->receipt($payment, $item);
        if ($item->amount === null) {
            return $receipt !== null ? new Candidate($item, null, $name, $receipt) : null;
        }
        $known = $receipt !== null || in_array($name, [PayerName::SAME, PayerName::LIKELY], true);
        if ($item->asks($amount)) {
            // De los ya pagados solo dice algo el de la misma persona.
            return $known || ! $item->paid ? new Candidate($item, null, $name, $receipt) : null;
        }
        $diff = Decimal::sub($amount, $item->amount);
        $near = (float) $diff < 0 || (float) $diff <= (float) $item->amount * self::NEAR;

        return ! $item->paid && $near && $known ? new Candidate($item, $diff, $name, $receipt) : null;
    }

    /** @return 'reference'|'amount'|null */
    private function receipt(BankPayment $payment, ExpectedPayment $item): ?string
    {
        $found = null;
        foreach ($this->expected->receipts[(string) $item->contactId] ?? [] as $receipt) {
            if ($payment->reference_bidx !== null && $receipt['reference'] !== null && BankNotices::bidx($payment->workspace_id, $receipt['reference']) === $payment->reference_bidx) {
                return 'reference';
            }
            // Con las dos referencias y distintas, es el comprobante de otro pago.
            $other = $payment->reference_bidx !== null && $receipt['reference'] !== null;
            if (! $other && $receipt['amount'] === $payment->amount && ($receipt['currency'] ?? $payment->currency) === $payment->currency
                && abs($receipt['at']->diffInHours($payment->paid_at ?? $payment->sent_at, false)) <= ExpectedPayments::RECEIPT_DAYS * 24) {
                $found = 'amount';
            }
        }

        return $found;
    }
}
