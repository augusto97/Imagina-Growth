<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\Models\SalesQuoteItem;
use App\Domain\SalesQuotes\Totals\QuoteTotals;
use Brick\Math\BigDecimal;

/**
 * Lo que ve el cliente en una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.3). De aquí salen la página, el PDF, la copia de
 * cada versión y la huella de lo que se aceptó: si algo se le muestra a la persona, tiene que estar aquí. Nada de adentro (de dónde
 * salió un renglón, cuánto vale hoy en el catálogo, quién la hizo) entra.
 *
 * @phpstan-type Line array{id: string, name: string, detail: string|null, unit: string|null, quantity: string, price: string|null, discount_type: string, discount: string|null, saved: string|null, amount: string|null, tax_rate: string|null, optional: bool, chosen: bool, change: string|null}
 * @phpstan-type Content array{number: int|null, version: int, title: string|null, currency: string, valid_until: string|null, lines: list<Line>, taxes: string, tax_rate: string|null, subtotal: string, saved: string, tax_lines: list<array{rate: string, base: string, amount: string}>, tax: string, total: string, deposit: string, balance: string, terms: string|null}
 */
final class QuoteContent
{
    /**
     * @param  list<string>|null  $chosen  los opcionales que marcó la persona (`sqi_…`); null: como los dejó el negocio
     * @return Content
     */
    public static function of(SalesQuote $quote, ?array $chosen = null): array
    {
        $items = $quote->items->values();
        $picked = fn (SalesQuoteItem $i): bool => $i->optional && ($chosen !== null ? in_array($i->publicId(), $chosen, true) : $i->chosen);
        $totals = self::totals($quote, $chosen);

        return [
            'number' => $quote->number,
            'version' => $quote->version,
            'title' => $quote->title,
            'currency' => $quote->currency,
            'valid_until' => $quote->valid_until?->toDateString(),
            'lines' => array_values($items->map(fn (SalesQuoteItem $i, int $n): array => [
                'id' => $i->publicId(),
                'name' => $i->name,
                'detail' => $i->detail,
                'unit' => $i->unit,
                'quantity' => $i->quantity,
                'price' => $i->price,
                'discount_type' => $i->discount_type,
                'discount' => $i->discount,
                'saved' => $totals->lines[$n]->discount,
                'amount' => $totals->lines[$n]->net,
                'tax_rate' => $i->tax_rate,
                'optional' => $i->optional,
                'chosen' => $picked($i),
                'change' => $totals->lines[$n]->change,
            ])->all()),
            'taxes' => $quote->taxes,
            'tax_rate' => $quote->tax_rate,
            'subtotal' => $totals->subtotal,
            'saved' => $totals->saved,
            'tax_lines' => $totals->taxes,
            'tax' => $totals->tax,
            'total' => $totals->total,
            'deposit' => $totals->deposit,
            'balance' => $totals->balance,
            'terms' => $quote->terms,
        ];
    }

    /** @param list<string>|null $chosen */
    public static function totals(SalesQuote $quote, ?array $chosen = null): QuoteTotals
    {
        return QuoteTotals::of(array_values($quote->items->map(fn (SalesQuoteItem $i) => $chosen !== null && $i->optional
            ? $i->line()->with(in_array($i->publicId(), $chosen, true)) : $i->line())->all()), $quote->quoteTerms());
    }

    /**
     * Lo que se está ofreciendo, sin el número, la versión ni hasta cuándo vale: si cambia, es otra versión.
     *
     * @param  Content  $content
     * @return array<string, mixed>
     */
    public static function offer(array $content): array
    {
        $lines = array_map(fn (array $l): array => array_diff_key($l, ['id' => 0]), $content['lines']);

        return ['lines' => $lines] + array_diff_key($content, ['number' => 0, 'version' => 0, 'valid_until' => 0]);
    }

    /**
     * La huella: la misma siempre para el mismo contenido, también después de guardarlo y leerlo.
     *
     * @param  array<string, mixed>  $content
     */
    public static function hash(array $content): string
    {
        return hash('sha256', (string) json_encode(self::sorted($content), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * La copia que se guardó de esa versión; null si es de antes de mandarla.
     *
     * @return Content|null
     */
    public static function atVersion(SalesQuote $quote, int $version): ?array
    {
        $event = SalesQuoteEvent::query()->where('quote_id', $quote->id)->where('version', $version)->whereIn('kind', ['sent', 'changed', 'renewed'])
            ->whereNotNull('snapshot')->orderByDesc('id')->first();

        /** @var Content|null */
        return $event?->snapshot;
    }

    /**
     * Qué cambió entre una y otra, para decírselo a la persona antes de que acepte. Con `name`, el renglón; con `from` y `to`, los dos
     * valores (en `discount`, lo que se ahorra; en `text`, solo si cambió el nombre).
     *
     * @param  Content  $before
     * @param  Content  $after
     * @return list<array{what: 'total'|'added'|'removed'|'price'|'quantity'|'discount'|'text'|'optional'|'taxes'|'deposit'|'terms'|'title'|'valid_until', name?: string, from?: string|null, to?: string|null}>
     */
    public static function changes(array $before, array $after): array
    {
        $out = self::moved($before['total'], $after['total']) ? [['what' => 'total', 'from' => $before['total'], 'to' => $after['total']]] : [];
        $gone = array_column($before['lines'], null, 'id');
        $taxes = [$before['taxes'], $before['tax_rate']] !== [$after['taxes'], $after['tax_rate']];
        foreach ($after['lines'] as $line) {
            $id = isset($gone[$line['id']]) ? $line['id'] : self::same($line, $gone, $after['lines']);
            if ($id === null) {
                $out[] = ['what' => 'added', 'name' => $line['name']];

                continue;
            }
            $was = $gone[$id];
            unset($gone[$id]);
            array_push($out, ...self::lineChanges($was, $line));
            $taxes = $taxes || self::moved($was['tax_rate'], $line['tax_rate']);
        }
        foreach ($gone as $line) {
            $out[] = ['what' => 'removed', 'name' => $line['name']];
        }
        if ($taxes) {
            $out[] = ['what' => 'taxes'];
        }
        if (self::moved($before['deposit'], $after['deposit'])) {
            $out[] = ['what' => 'deposit', 'from' => $before['deposit'], 'to' => $after['deposit']];
        }
        if ($before['terms'] !== $after['terms']) {
            $out[] = ['what' => 'terms'];
        }
        foreach (['title', 'valid_until'] as $what) {
            if ($before[$what] !== $after[$what]) {
                $out[] = ['what' => $what, 'from' => $before[$what], 'to' => $after[$what]];
            }
        }

        return $out;
    }

    /**
     * Quitar un renglón y volver a escribirlo con el mismo nombre es el mismo renglón para quien lo lee.
     *
     * @param  Line  $line
     * @param  array<string, Line>  $gone
     * @param  list<Line>  $now
     */
    private static function same(array $line, array $gone, array $now): ?string
    {
        $kept = array_column($now, 'id');
        foreach ($gone as $id => $was) {
            if ($was['name'] === $line['name'] && ! in_array($id, $kept, true)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @param  Line  $was
     * @param  Line  $line
     * @return list<array{what: 'price'|'quantity'|'discount'|'text'|'optional', name: string, from?: string|null, to?: string|null}>
     */
    private static function lineChanges(array $was, array $line): array
    {
        $out = [];
        foreach (['price', 'quantity'] as $what) {
            if (self::moved($was[$what], $line[$what])) {
                $out[] = ['what' => $what, 'name' => $line['name'], 'from' => $was[$what], 'to' => $line[$what]];
            }
        }
        if ($was['discount_type'] !== $line['discount_type'] && ($was['discount'] ?? $line['discount']) !== null || self::moved($was['discount'], $line['discount'])) {
            $out[] = ['what' => 'discount', 'name' => $line['name'], 'from' => $was['saved'], 'to' => $line['saved']];
        }
        if ([$was['name'], $was['detail'], $was['unit']] !== [$line['name'], $line['detail'], $line['unit']]) {
            $out[] = ['what' => 'text', 'name' => $line['name']] + ($was['name'] !== $line['name'] ? ['from' => $was['name'], 'to' => $line['name']] : []);
        }
        if ($was['optional'] !== $line['optional']) {
            $out[] = ['what' => 'optional', 'name' => $line['name'], 'to' => $line['optional'] ? '1' : '0'];
        }

        return $out;
    }

    private static function moved(?string $a, ?string $b): bool
    {
        return $a === null || $b === null ? $a !== $b : ! BigDecimal::of($a)->isEqualTo($b);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }
}
