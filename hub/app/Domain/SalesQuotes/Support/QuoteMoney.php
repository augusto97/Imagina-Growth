<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Support\Money\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cuánto han pagado de una cotización y qué sigue por cobrar (0.92.0, docs/diseno/venta-en-el-chat.md §2.3). La única cuenta: la página,
 * la franja del chat y lo que se cobra salen de aquí. Suma los cobros de `payment_links` que llevan su `sales_quote_id`, con pasarela o
 * anotados a mano; un pago devuelto deja de contar solo.
 */
final readonly class QuoteMoney
{
    /**
     * @param  string  $left  lo que falta del total
     * @param  'deposit'|'payment'|null  $kind  qué se cobra ahora: el anticipo, todo (o lo que falta), o null si ya no debe nada
     * @param  string  $next  de cuánto es ese cobro
     * @param  PaymentLink|null  $pending  el que ya se le mandó y sigue vivo, para no cobrarle dos veces; primero el que ya se está pagando
     * @param  CarbonImmutable|null  $lastAt  cuándo llegó el último pago (solo con `many`)
     */
    private function __construct(public string $paid, public string $left, public ?string $kind, public string $next, public ?PaymentLink $pending, public ?CarbonImmutable $lastAt = null) {}

    public static function of(SalesQuote $quote): self
    {
        return self::from($quote, self::paid($quote), PaymentLink::live(PaymentLink::query()->where('sales_quote_id', $quote->id))->orderByRaw('processing_at IS NULL')->orderByDesc('id')->first());
    }

    /**
     * Lo mismo para varias, en dos consultas. Las que no se han mandado no salen: nadie paga un borrador.
     *
     * @param  iterable<SalesQuote>  $quotes
     * @return array<string, self> por `sales_quotes.id`
     */
    public static function many(iterable $quotes): array
    {
        $sent = [];
        foreach ($quotes as $quote) {
            if ($quote->sent_at !== null) {
                $sent[$quote->id] = $quote;
            }
        }
        if ($sent === []) {
            return [];
        }
        $paid = PaymentLink::query()->whereIn('sales_quote_id', array_keys($sent))->where('status', 'paid')->whereNotNull('counts_in')
            ->groupBy('sales_quote_id')->selectRaw('sales_quote_id, SUM(paid_amount) AS total, MAX(paid_at) AS last_at')->toBase()->get()->keyBy('sales_quote_id');
        $pending = PaymentLink::live(PaymentLink::query()->whereIn('sales_quote_id', array_keys($sent)))->orderByRaw('processing_at IS NULL')->orderByDesc('id')->get()
            ->unique('sales_quote_id')->keyBy('sales_quote_id');

        return array_map(fn (SalesQuote $q): self => self::from($q, Decimal::of((string) ($paid->get($q->id)->total ?? '0')), $pending->get($q->id), $paid->get($q->id)->last_at ?? null), $sent);
    }

    private static function from(SalesQuote $quote, string $paid, ?PaymentLink $pending, ?string $lastAt = null): self
    {
        $left = BigDecimal::of($quote->total)->minus($paid);
        $left = Decimal::of($left->isNegative() ? '0' : (string) $left);
        $deposit = BigDecimal::of($quote->deposit)->minus($paid);
        $owes = BigDecimal::of($left)->isPositive();
        $first = $owes && $deposit->isPositive();

        return new self($paid, $left, match (true) {
            ! $owes => null, $first => 'deposit', default => 'payment'
        }, $first ? Decimal::of((string) $deposit) : $left, $pending, $lastAt !== null ? CarbonImmutable::parse($lastAt, 'UTC') : null);
    }

    public static function paid(SalesQuote $quote): string
    {
        return Decimal::of((string) self::counted($quote->id)->sum('paid_amount'));
    }

    /** Si todavía debía algo sin contar ese pago. Uno que llega cuando ya está todo pagado no es otra venta: hay que devolverlo. */
    public static function owes(string $quoteId, PaymentLink $but): bool
    {
        $quote = SalesQuote::query()->find($quoteId);

        return $quote === null || BigDecimal::of($quote->total)->isGreaterThan(Decimal::of((string) self::counted($quoteId)->whereKeyNot($but->id)->sum('paid_amount')));
    }

    /** @return Builder<PaymentLink> */
    private static function counted(string $quoteId): Builder
    {
        return PaymentLink::query()->where('sales_quote_id', $quoteId)->where('status', 'paid')->whereNotNull('counts_in');
    }
}
