<?php

use App\Domain\Services\Leads\Close\SaidMoney;

/*
 * El valor que hay en lo que dijo el cliente (0.92.0, docs/diseno/venta-en-el-chat.md §3): una cifra clara, o nada.
 */

it('lee una cifra clara, como la dice la gente', function (string $said, string $currency, string $amount) {
    expect(SaidMoney::amount($said, null, $currency))->toBe($amount);
})->with([
    ['2 millones', 'COP', '2000000.00'],
    ['2 palos', 'COP', '2000000.00'],
    ['un palo', 'COP', '1000000.00'],
    ['millón y medio', 'COP', '1500000.00'],
    ['un millón y medio', 'COP', '1500000.00'],
    ['2 millones y medio', 'COP', '2500000.00'],
    ['dos y medio millones', 'COP', '2500000.00'],
    ['1.5 millones', 'COP', '1500000.00'],
    ['1,5 palos', 'COP', '1500000.00'],
    ['medio millón', 'COP', '500000.00'],
    ['350 mil', 'COP', '350000.00'],
    ['350mil', 'COP', '350000.00'],
    ['350k', 'COP', '350000.00'],
    ['80 lucas', 'COP', '80000.00'],
    ['doscientos mil', 'COP', '200000.00'],
    ['ciento cincuenta mil', 'COP', '150000.00'],
    ['treinta y cinco mil', 'COP', '35000.00'],
    ['2 millones 500 mil', 'COP', '2500000.00'],
    ['2 millones y 500 mil', 'COP', '2500000.00'],
    ['$1.200.000', 'COP', '1200000.00'],
    ['1,200,000', 'MXN', '1200000.00'],
    ['$ 850.000 máximo', 'COP', '850000.00'],
    ['hasta 3 millones', 'COP', '3000000.00'],
    ['unos 900 mil pesos', 'COP', '900000.00'],
    ['200 dólares', 'USD', '200.00'],
    ['200', 'USD', '200.00'],
    ['1500', 'MXN', '1500.00'],
    ['12,50 usd', 'USD', '12.50'],
]);

it('con un rango, dos cifras, otra moneda o algo que se puede leer de dos formas, no propone nada', function (string $said, string $currency, ?string $quote = null) {
    expect(SaidMoney::amount($said, $quote, $currency))->toBeNull();
})->with([
    ['entre 2 y 3 palos', 'COP'],
    ['3 palos', 'COP', 'tengo entre 2 y 3 palos'],
    ['2 palos', 'COP', 'por ahí 2 o 3 palos'],
    ['2 millones', 'COP', 'de 2 millones a 3 millones'],
    ['200 a 300 mil', 'COP'],
    ['2-3 millones', 'COP'],
    ['dos o tres millones', 'COP'],
    ['200', 'COP'],
    ['5', 'COP'],
    ['2000', 'COP'],
    ['500 dólares', 'COP'],
    ['2 millones de pesos', 'USD'],
    ['200 mil al mes', 'COP'],
    ['50 mil', 'COP', 'máximo 50 mil por persona'],
    ['desde 2 millones', 'COP'],
    ['más de 2 millones', 'COP'],
    ['1.250 millones', 'COP'],
    ['3 cuartos', 'USD'],
    ['10%', 'USD'],
    ['lo que cueste', 'COP'],
    ['bajo', 'COP'],
    ['', 'COP'],
]);

it('otra cifra en la misma frase no la vuelve un rango', function () {
    expect(SaidMoney::amount('2 millones', 'son 3 habitaciones y tengo 2 millones', 'COP'))->toBe('2000000.00')
        ->and(SaidMoney::amount('2 millones', 'el otro me cobra 4 millones, yo tengo 2 millones', 'COP'))->toBe('2000000.00');
});

it('de un rango leído a medias toma el rango completo', function (string $said, string $quote, ?string $whole) {
    expect(SaidMoney::wholeRange($said, $quote))->toBe($whole);
})->with([
    ['3 palos', 'Tengo entre 2 y 3 palos para eso', 'entre 2 y 3 palos'],
    ['2 millones', 'unos 2 millones o 3 millones', '2 millones o 3 millones'],
    ['500', 'de 300-500 mil', '300-500 mil'],
    ['tres millones', 'dos o tres millones', 'dos o tres millones'],
    ['2 millones', 'tengo 2 millones', null],
    ['entre 2 y 3 palos', 'Tengo entre 2 y 3 palos', null],
]);
