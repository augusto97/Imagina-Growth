<?php

use App\Domain\Inbox\Incidents\IncidentGroups;
use App\Domain\Inbox\Incidents\IncidentWords;
use App\Domain\Inbox\Incidents\Usual;
use App\Domain\Inbox\Incidents\Writer;

/** @param  list<string>  $texts  lo que escribió cada persona; varios mensajes de la misma, con « / » */
function igrIncidentWriters(array $texts, bool $invited = false, ?string $campaign = null, string $prefix = 'p'): array
{
    $out = [];
    foreach ($texts as $i => $text) {
        $words = IncidentWords::of($text);
        $out[$prefix.$i] = new Writer($prefix.$i, $words, ['c'.$prefix.$i => 1000 + $i], invited: $invited, campaign: $campaign);
    }

    return $out;
}

/** @param  list<string>  $ways */
function igrIncidentMany(int $n, array $ways): array
{
    return array_map(fn (int $i): string => $ways[$i % count($ways)], range(0, $n - 1));
}

const IGR_COUPON_WAYS = [
    'Hola, el cupón NAVIDAD no funciona', 'buenas / no me deja poner el cupon navidad', 'Me sale error con el código NAVIDAD', 'el descuento no se aplica, puse navidad',
    'no me sirve el cupón', 'Buenas tardes, estoy intentando comprar y el cupón navidad me dice que es inválido',
];
const IGR_SHIPPING_WAYS = ['no me ha llegado el pedido', 'mi envío no llega y ya pasaron 8 días', 'Hola / mi pedido no ha llegado', 'nunca me llegó el paquete'];

it('sabe cuándo algo falla y cuándo no', function (string $text, bool $fails): void {
    expect(in_array(IncidentWords::FAILS, IncidentWords::of($text), true))->toBe($fails);
})->with([
    ['El cupón no funciona', true],
    ['no me deja pagar', true],
    ['La página se cayó', true],
    ['no me ha llegado el pedido', true],
    ['me sale un error al pagar', true],
    ['nadie me contesta el teléfono', true],
    ['No puedo entrar a la app', true],
    ['¿a qué hora abren?', false],
    ['no, gracias', false],
    ['no hay problema, mañana paso', false],
    ['ya funcionó, gracias', false],
    ['sin ningún inconveniente', false],
    ['no sé si llevar la talla M', false],
    ['¿no tienen en azul?', false],
]);

it('dice lo mismo con palabras distintas', function (): void {
    foreach (['el cupón no funciona', 'el código de descuento no me sirve', 'no aplica la promo'] as $text) {
        expect(IncidentWords::of($text))->toContain('$cupon', IncidentWords::FAILS);
    }
    // El código para seguir un pedido no es un cupón.
    expect(IncidentWords::of('el código de rastreo no funciona'))->not->toContain('$cupon');
    foreach (['la página no abre', 'no me carga la web', 'no puedo entrar al sitio'] as $text) {
        expect(IncidentWords::of($text))->toContain('$web', IncidentWords::FAILS);
    }
});

it('junta a treinta por el cupón y aparte a diez por el envío', function (): void {
    $writers = igrIncidentWriters(igrIncidentMany(30, IGR_COUPON_WAYS), prefix: 'a') + igrIncidentWriters(igrIncidentMany(10, IGR_SHIPPING_WAYS), prefix: 'b');
    $groups = IncidentGroups::find($writers);

    expect($groups)->toHaveCount(2)
        ->and($groups[0]->people)->toHaveCount(30)
        ->and($groups[0]->failing)->toBeTrue()
        ->and($groups[1]->people)->toHaveCount(10)
        ->and(array_filter($groups[1]->people, fn (string $p): bool => str_starts_with($p, 'a')))->toBe([]);
});

it('no junta lo que solo comparte una palabra', function (): void {
    // Todos dicen que algo falla, cada uno de otra cosa.
    $groups = IncidentGroups::find(igrIncidentWriters([
        'no me deja pagar', 'la página no abre', 'el cupón no funciona', 'no ha llegado mi pedido', 'el teléfono está dañado', 'no puedo cambiar la cita', 'la factura salió mal', 'no me llega el correo',
        'el uniforme llegó roto', 'no encuentro la talla',
    ]));

    expect($groups)->toBe([]);
});

it('a quien le escribió una campaña solo lo cuenta si algo le falla', function (): void {
    $asking = igrIncidentWriters(igrIncidentMany(40, ['quiero el cupón', '¿cómo uso el cupón NAVIDAD?', 'el cupón de navidad para qué sirve']), invited: true, campaign: 'cmp1');
    expect(IncidentGroups::find($asking))->toBe([]);

    $failing = igrIncidentWriters(igrIncidentMany(12, IGR_COUPON_WAYS), invited: true, campaign: 'cmp1', prefix: 'f');
    $groups = IncidentGroups::find($asking + $failing);
    expect($groups)->toHaveCount(1)->and($groups[0]->people)->toHaveCount(12);
});

it('«no me sirve» a secas se entiende por la campaña que contestan', function (): void {
    $writers = igrIncidentWriters(igrIncidentMany(5, ['no me sirve', 'No funciona', 'no me deja']), invited: true, campaign: 'cmp1')
        + igrIncidentWriters(igrIncidentMany(7, ['el cupón no funciona']), invited: true, campaign: 'cmp1', prefix: 'c')
        + igrIncidentWriters(igrIncidentMany(4, ['no funciona']), prefix: 'x');
    $groups = IncidentGroups::find($writers);

    // Los cuatro que no recibieron nada no dicen de qué hablan: no se suman.
    expect($groups)->toHaveCount(1)->and($groups[0]->people)->toHaveCount(12);
    // Y si todos contestan así, también es uno.
    $groups = IncidentGroups::find(igrIncidentWriters(igrIncidentMany(9, ['no me sirve', 'No funciona', 'no me deja']), invited: true, campaign: 'cmp1'));
    expect($groups)->toHaveCount(1)->and($groups[0]->people)->toHaveCount(9);
});

it('también ve una pregunta que hacen muchos, pero pide más gente', function (): void {
    $ways = ['¿abren mañana 25?', '¿mañana 25 hay atención?', 'A qué hora abren mañana?', 'mañana 25 atienden?'];
    expect(IncidentGroups::find(igrIncidentWriters(igrIncidentMany(8, $ways))))->toBe([]);
    $groups = IncidentGroups::find(igrIncidentWriters(igrIncidentMany(14, $ways)));
    expect($groups)->toHaveCount(1)->and($groups[0]->failing)->toBeFalse()->and(count($groups[0]->people))->toBeGreaterThanOrEqual(12);
});

it('reconoce después a quien escribe por lo mismo', function (): void {
    [$group] = IncidentGroups::find(igrIncidentWriters(igrIncidentMany(12, IGR_COUPON_WAYS)));
    $belongs = fn (string $text): bool => IncidentGroups::belongs(IncidentWords::of($text), $group->words);

    expect($belongs('no puedo usar el cupón'))->toBeTrue()
        ->and($belongs('el cupón de navidad quedó bloqueado'))->toBeTrue()
        ->and($belongs('¿el cupón sirve para envíos?'))->toBeFalse()
        ->and($belongs('no me llega el pedido'))->toBeFalse()
        ->and($belongs('hola'))->toBeFalse();
});

it('lo compara con lo normal de ese día y esa hora', function (int $people, int $writers, bool $failing, Usual $usual, bool $told): void {
    expect($usual->unusual($people, $writers, $failing))->toBe($told);
})->with([
    'tres no son nada' => [3, 5, true, new Usual(0.0, 0, 0.0, 10), false],
    'seis por algo que nunca pasa' => [6, 9, true, new Usual(0.0, 0, 0.0, 10), true],
    'una pregunta pide diez' => [6, 9, false, new Usual(0.0, 0, 0.0, 10), false],
    'siempre preguntan veinte' => [24, 60, false, new Usual(20.0, 23, 0.33, 10), false],
    'el triple de lo de siempre' => [66, 100, false, new Usual(20.0, 23, 0.3, 10), true],
    'todo está cinco veces más lleno y preguntan lo de siempre' => [25, 250, false, new Usual(4.0, 6, 0.1, 10), false],
    'pero si es algo que falla, se quiere saber ese día también' => [25, 250, true, new Usual(4.0, 6, 0.1, 10), true],
    'un negocio nuevo no sabe qué es normal' => [15, 20, false, new Usual(0.0, 0, 0.0, 2), false],
    'pero si algo falla sí avisa' => [9, 20, true, new Usual(0.0, 0, 0.0, 2), true],
]);
