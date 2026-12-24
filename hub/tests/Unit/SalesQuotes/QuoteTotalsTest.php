<?php

declare(strict_types=1);

use App\Domain\SalesQuotes\Totals\QuoteLine;
use App\Domain\SalesQuotes\Totals\QuoteTerms;
use App\Domain\SalesQuotes\Totals\QuoteTotals;

/*
 * Las cuentas de una cotización (0.92.0). Los casos son los mismos que pasa el panel (`features/sales-quotes/totals.test.ts`): si uno de
 * los dos cambia una regla, el otro falla.
 */

/** @return list<array{name: string, lines: list<array<string, mixed>>, terms: array<string, mixed>, totals: array<string, mixed>}> */
function quoteCases(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/fixtures/sales-quotes/totals.json'), true, 512, JSON_THROW_ON_ERROR);
}

/** @param array<string, mixed> $l */
function quoteLine(array $l): QuoteLine
{
    return new QuoteLine($l['quantity'], $l['price'], $l['discount_type'], $l['discount'], $l['tax_rate'], $l['optional'], $l['chosen']);
}

it('suma igual que el panel', function (array $case) {
    $t = $case['terms'];
    $totals = QuoteTotals::of(array_map(quoteLine(...), $case['lines']), new QuoteTerms($t['currency'], $t['taxes'], $t['tax_rate'], $t['deposit_type'], $t['deposit']));

    expect($totals->toArray())->toBe($case['totals']);
})->with(fn (): array => collect(quoteCases())->mapWithKeys(fn (array $c): array => [$c['name'] => [$c]])->all());

it('lo que se ve cuadra: los renglones suman el subtotal, y el anticipo con lo que queda suman el total', function () {
    mt_srand(92);
    for ($i = 0; $i < 400; $i++) {
        $lines = [];
        for ($j = mt_rand(1, 12); $j > 0; $j--) {
            $lines[] = new QuoteLine(
                (string) (mt_rand(1, 40_000) / 1000), number_format(mt_rand(0, 90_000_000) / 100, 2, '.', ''), mt_rand(0, 1) === 1 ? 'percent' : 'amount',
                mt_rand(0, 2) === 0 ? null : (string) mt_rand(0, 100), [null, '0', '5', '8.25'][mt_rand(0, 3)], mt_rand(0, 3) === 0, mt_rand(0, 1) === 1,
            );
        }
        $currency = ['COP', 'MXN'][mt_rand(0, 1)];
        $terms = new QuoteTerms($currency, ['none', 'included', 'added'][mt_rand(0, 2)], '19', ['none', 'percent', 'amount'][mt_rand(0, 2)], (string) mt_rand(1, 100));
        $t = QuoteTotals::of($lines, $terms);
        $cents = fn (string $v): int => (int) str_replace('.', '', $v);

        $net = array_sum(array_map(fn ($l): int => $l->counts ? $cents((string) $l->net) : 0, $t->lines));
        $tax = array_sum(array_map(fn (array $x): int => $cents($x['amount']), $t->taxes));
        expect($net)->toBe($cents($t->subtotal))->and($tax)->toBe($cents($t->tax))
            ->and($cents($t->subtotal) + ($terms->taxes === 'added' ? $tax : 0))->toBe($cents($t->total))
            ->and($cents($t->deposit) + $cents($t->balance))->toBe($cents($t->total))
            ->and($currency === 'COP' ? $cents($t->total.'') % 100 : 0)->toBe(0);
    }
});

it('no acepta un valor que no se puede cobrar', function (Closure $make) {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'cantidad en cero' => [fn () => new QuoteLine('0', '100')],
    'cantidad negativa' => [fn () => new QuoteLine('-1', '100')],
    'cuatro decimales' => [fn () => new QuoteLine('1.2345', '100')],
    'precio negativo' => [fn () => new QuoteLine('1', '-100')],
    'precio en notación científica' => [fn () => new QuoteLine('1', '1e9')],
    'precio con coma' => [fn () => new QuoteLine('1', '1.250,50')],
    'más de 100 % de descuento' => [fn () => new QuoteLine('1', '100', 'percent', '101')],
    'un descuento que no existe' => [fn () => new QuoteLine('1', '100', 'total', '10')],
    'impuesto aparte sin decir cuál' => [fn () => new QuoteTerms('COP', 'added')],
    'anticipo sin valor' => [fn () => new QuoteTerms('COP', 'none', null, 'percent')],
    'anticipo de 0 %' => [fn () => new QuoteTerms('COP', 'none', null, 'percent', '0')],
    'una moneda que no es' => [fn () => new QuoteTerms('pesos')],
]);
