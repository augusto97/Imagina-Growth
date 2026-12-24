<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Totals;

use App\Domain\Commerce\Support\OrderActions;
use App\Support\Money\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * **La única que suma una cotización** (0.92.0, docs/diseno/venta-en-el-chat.md §2.1): el panel, la página del cliente, el PDF, el
 * mensaje, el lead y lo que se cobra salen de aquí. `features/sales-quotes/totals.ts` hace la misma cuenta mientras se escribe, para no
 * esperar al hub, y las dos pasan los mismos casos (`tests/fixtures/sales-quotes/totals.json`); lo que se guarda, se acepta y se cobra
 * es siempre esto.
 *
 * Las cuentas se hacen de modo que la persona pueda repetirlas con lo que ve:
 *
 * - Cada renglón se redondea a la moneda (los pesos colombianos no llevan decimales) y **el subtotal es la suma de esos renglones**, no
 *   de los decimales que quedaron por fuera.
 * - El impuesto se calcula sobre la suma de los renglones que tienen el mismo porcentaje, no uno por uno.
 * - El anticipo va hacia arriba, como en las citas (`DepositAmount`), y nunca pasa del total.
 */
final readonly class QuoteTotals
{
    /** Lo más que cabe en un cobro (`payment_links.amount`). */
    public const MAX_TOTAL = '999999999999.99';

    /**
     * @param  list<LineTotals>  $lines  en el mismo orden que entraron
     * @param  string  $subtotal  la suma de los renglones que cuentan, ya con su descuento
     * @param  string  $saved  cuánto se descontó en todos («Ahorras $50.000»)
     * @param  list<array{rate: string, base: string, amount: string}>  $taxes  un renglón por porcentaje, el más alto primero; sin los que no llevan
     * @param  string  $tax  la suma de los impuestos. Con «ya incluidos», cuánto del total es impuesto
     * @param  string  $deposit  lo que se paga al aceptar; «0.00» sin anticipo
     * @param  string  $balance  lo que queda después del anticipo
     * @param  int  $missing  cuántos renglones no tienen precio, también los opcionales: con uno solo no se puede mandar
     */
    private function __construct(
        public array $lines,
        public string $subtotal,
        public string $saved,
        public array $taxes,
        public string $tax,
        public string $total,
        public string $deposit,
        public string $balance,
        public int $missing,
    ) {}

    /** @param list<QuoteLine> $lines */
    public static function of(array $lines, QuoteTerms $terms): self
    {
        $places = OrderActions::decimals($terms->currency);
        $all = array_map(fn (QuoteLine $l): array => self::line($l, $places), $lines);
        $sum = self::sum($lines, $all, $terms, $places);

        $saved = BigDecimal::zero();
        $out = [];
        foreach ($lines as $i => $line) {
            [$gross, $discount, $net] = $all[$i];
            $saved = $line->counts() && $discount !== null ? $saved->plus($discount) : $saved;
            $change = null;
            if ($line->optional && $net !== null) {
                $other = self::sum(array_replace($lines, [$i => $line->with(! $line->chosen)]), $all, $terms, $places)['total'];
                $change = self::text($other->minus($sum['total'])->abs());
            }
            $out[] = new LineTotals(self::maybe($gross), self::maybe($discount), self::maybe($net), $line->counts(), $change);
        }

        $deposit = self::deposit($sum['total'], $terms, $places);

        return new self(
            $out, self::text($sum['subtotal']), self::text($saved), $sum['taxes'], self::text($sum['tax']), self::text($sum['total']), self::text($deposit),
            self::text($sum['total']->minus($deposit)), count(array_filter($all, fn (array $a): bool => $a[2] === null)),
        );
    }

    /** Todos tienen precio y cabe en un cobro. Que haya algo que cobrar lo decide quien la manda: todo puede ser opcional. */
    public function complete(): bool
    {
        return $this->missing === 0 && $this->lines !== [] && BigDecimal::of($this->total)->isLessThanOrEqualTo(self::MAX_TOTAL);
    }

    /**
     * Lo que se guarda, se muestra y se firma.
     *
     * @return array{lines: list<array{gross: string|null, discount: string|null, net: string|null, counts: bool, change: string|null}>, subtotal: string, saved: string, taxes: list<array{rate: string, base: string, amount: string}>, tax: string, total: string, deposit: string, balance: string, missing: int, complete: bool}
     */
    public function toArray(): array
    {
        return [
            'lines' => array_map(fn (LineTotals $l): array => ['gross' => $l->gross, 'discount' => $l->discount, 'net' => $l->net, 'counts' => $l->counts, 'change' => $l->change], $this->lines),
            'subtotal' => $this->subtotal, 'saved' => $this->saved, 'taxes' => $this->taxes, 'tax' => $this->tax, 'total' => $this->total,
            'deposit' => $this->deposit, 'balance' => $this->balance, 'missing' => $this->missing, 'complete' => $this->complete(),
        ];
    }

    /**
     * @param  int<0, max>  $places
     * @return array{?BigDecimal, ?BigDecimal, ?BigDecimal} bruto, descuento y lo que vale
     */
    private static function line(QuoteLine $line, int $places): array
    {
        if ($line->price === null) {
            return [null, null, null];
        }
        // El precio de cada uno no se redondea: mil volantes a $85,50 valen $85.500, no $86.000.
        $gross = BigDecimal::of($line->quantity)->multipliedBy($line->price)->toScale($places, RoundingMode::HalfUp);
        $off = BigDecimal::of($line->discount ?? '0');
        $discount = $line->discountType === 'percent' ? $gross->multipliedBy($off)->dividedBy(100, $places, RoundingMode::HalfUp) : $off->toScale($places, RoundingMode::HalfUp);
        $discount = $discount->isGreaterThan($gross) ? $gross : $discount;

        return [$gross, $discount, $gross->minus($discount)];
    }

    /**
     * @param  array<int, QuoteLine>  $lines
     * @param  array<int, array{?BigDecimal, ?BigDecimal, ?BigDecimal}>  $all
     * @param  int<0, max>  $places
     * @return array{subtotal: BigDecimal, taxes: list<array{rate: string, base: string, amount: string}>, tax: BigDecimal, total: BigDecimal}
     */
    private static function sum(array $lines, array $all, QuoteTerms $terms, int $places): array
    {
        $subtotal = $tax = BigDecimal::zero();
        $bases = [];
        foreach ($lines as $i => $line) {
            $net = $all[$i][2];
            if ($net === null || ! $line->counts()) {
                continue;
            }
            $subtotal = $subtotal->plus($net);
            $rate = Decimal::of($line->taxRate ?? $terms->taxRate ?? '0');
            if ($terms->taxes !== 'none' && BigDecimal::of($rate)->isPositive()) {
                $bases[$rate] = ($bases[$rate] ?? BigDecimal::zero())->plus($net);
            }
        }
        uksort($bases, fn (int|string $a, int|string $b): int => BigDecimal::of((string) $b)->compareTo(BigDecimal::of((string) $a)));
        $taxes = [];
        foreach ($bases as $rate => $base) {
            $rate = BigDecimal::of((string) $rate);
            $amount = $base->multipliedBy($rate)->dividedBy($terms->taxes === 'included' ? $rate->plus(100) : 100, $places, RoundingMode::HalfUp);
            $tax = $tax->plus($amount);
            $taxes[] = ['rate' => (string) $rate->strippedOfTrailingZeros()->toScale(max(0, $rate->strippedOfTrailingZeros()->getScale())), 'base' => self::text($base), 'amount' => self::text($amount)];
        }

        return ['subtotal' => $subtotal, 'taxes' => $taxes, 'tax' => $tax, 'total' => $terms->taxes === 'added' ? $subtotal->plus($tax) : $subtotal];
    }

    /** @param int<0, max> $places */
    private static function deposit(BigDecimal $total, QuoteTerms $terms, int $places): BigDecimal
    {
        $part = match ($terms->depositType) {
            'percent' => $total->multipliedBy($terms->deposit ?? '0')->dividedBy(100, $places, RoundingMode::Up),
            'amount' => BigDecimal::of($terms->deposit ?? '0')->toScale($places, RoundingMode::Up),
            default => BigDecimal::zero(),
        };

        return $part->isGreaterThan($total) ? $total : $part;
    }

    private static function text(BigDecimal $value): string
    {
        return Decimal::of((string) $value);
    }

    private static function maybe(?BigDecimal $value): ?string
    {
        return $value !== null ? self::text($value) : null;
    }
}
