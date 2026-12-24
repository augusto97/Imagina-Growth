<?php

use App\Domain\HelpPage\Support\HelpItem;
use App\Domain\HelpPage\Support\HelpSearch;
use App\Domain\HelpPage\Support\HelpSlug;
use App\Domain\HelpPage\Support\HelpTopics;

/* El buscador de la página de ayuda (0.91.0): por palabras, sin tildes ni mayúsculas y con plurales, sobre lo que está a la vista. Sin IA. */

function item(string $title, string $body, string $slug = '', ?string $topic = null): HelpItem
{
    return new HelpItem(ref: 'kns_'.md5($title), kind: 'faq', title: $title, body: $body, slug: $slug !== '' ? $slug : HelpSlug::from($title), topic: $topic, shown: true);
}

/**
 * @param  list<HelpItem>  $items
 * @return list<string> los títulos, del que mejor responde al que menos
 */
function found(array $items, string $query): array
{
    return array_column(HelpSearch::find(array_map(fn (HelpItem $i): array => HelpSearch::entry($i, 'Compras'), $items), $query), 'title');
}

beforeEach(function () {
    $this->items = [
        item('¿Hacen envíos a todo el país?', 'Sí. Llegan en 2 a 5 días hábiles.'),
        item('¿Puedo cambiar la talla?', 'Tienes 30 días. Trae la prenda sin usar y te la cambiamos por la talla que necesites.'),
        item('Garantía', 'Un año por defectos de fábrica. El envío de vuelta lo pagamos nosotros.'),
        item('¿Cómo devuelvo un producto?', 'Escríbenos y te decimos cómo hacer la devolución del dinero.'),
        item('Medios de pago', 'Tarjeta, PSE, Nequi y contraentrega.'),
    ];
});

it('encuentra igual «envio», «envíos», «ENVÍO» y «¿hacen envios?»', function () {
    foreach (['envio', 'envíos', 'ENVÍO', '¿Hacen envios?', 'envi'] as $q) {
        expect(found($this->items, $q)[0] ?? null)->toBe('¿Hacen envíos a todo el país?', $q);
    }
});

it('entiende cómo lo dice la gente', function (string $query, string $title) {
    expect(found($this->items, $query)[0] ?? null)->toBe($title);
})->with([
    ['cambio de talla', '¿Puedo cambiar la talla?'],
    ['cambios de tallas', '¿Puedo cambiar la talla?'],
    ['¿tienen domicilios?', '¿Hacen envíos a todo el país?'],
    ['devolusion', '¿Cómo devuelvo un producto?'],
    ['garantias', 'Garantía'],
    ['garntia', 'Garantía'],
    ['como pago', 'Medios de pago'],
    ['reembolso', '¿Cómo devuelvo un producto?'],
]);

it('dos palabras que solo empiezan igual no son la misma', function () {
    $items = [...$this->items, item('Colores', 'Los que ves en la tienda.')];
    expect(found($items, 'medida especial'))->not->toContain('Medios de pago')->and(found($items, 'colonia'))->toBe([])
        ->and(found($items, 'cambiarla')[0] ?? null)->toBe('¿Puedo cambiar la talla?')->and(found($items, 'defectuosos')[0] ?? null)->toBe('Garantía');
});

it('sin nada parecido no inventa: vacío', function () {
    foreach (['parqueadero', 'xyzw', '¿?', 'de la', ''] as $q) {
        expect(found($this->items, $q))->toBe([], $q);
    }
    // De dos palabras, la que importa no está.
    expect(found($this->items, 'parqueadero motos'))->toBe([]);
});

it('con mil respuestas sigue siendo rápido y pone primero la del título', function () {
    $entries = [];
    for ($i = 0; $i < 1000; $i++) {
        $entries[] = HelpSearch::entry(item("Pregunta número {$i} sobre cosas", str_repeat("El envío {$i} tarda y se paga aparte. ", 20)), 'Otras');
    }
    $entries[] = HelpSearch::entry(item('¿Cuánto vale el envío?', 'Depende.'), 'Envíos');
    // Lo que gasta el procesador y no el reloj: con la máquina ocupada, el reloj no dice si la búsqueda es lenta.
    $spent = function (): float {
        $use = (array) getrusage();

        return $use['ru_utime.tv_sec'] + $use['ru_utime.tv_usec'] / 1_000_000;
    };
    $start = $spent();
    $hits = HelpSearch::find($entries, 'cuanto vale el envío');
    expect($spent() - $start)->toBeLessThan(0.6)->and($hits[0]['title'])->toBe('¿Cuánto vale el envío?')->and(count($hits))->toBeLessThanOrEqual(HelpSearch::MAX);
});

it('una dirección que se lee, sin cortar palabras y sin pisar las de la app', function () {
    expect(HelpSlug::from('¿Cuánto tarda el envío a Medellín?'))->toBe('cuanto-tarda-el-envio-a-medellin')
        ->and(HelpSlug::from('🎉🎉'))->toBe('respuesta')
        ->and(HelpSlug::from(str_repeat('palabras muy largas ', 20)))->toBe('palabras-muy-largas-palabras-muy-largas-palabras-muy-largas')
        ->and(HelpSlug::free('Tema', []))->toBe('tema-2')
        ->and(HelpSlug::free('Envíos', []))->toBe('envios-2')   // la política de envíos de la ficha
        ->and(HelpSlug::free('Garantía', ['garantia', 'garantia-2']))->toBe('garantia-3');
});

it('propone un tema por las palabras, y lo que no sabe va a «Otras preguntas»', function (string $text, ?string $key) {
    expect(HelpTopics::guess($text))->toBe($key);
})->with([
    ['¿Hacen domicilios a Envigado?', 'envios'],
    ['¿Puedo cambiar la talla?', 'cambios'],
    ['¿Reciben Nequi o pagos contraentrega?', 'pagos'],
    ['¿A qué hora abren los sábados?', 'horarios'],
    ['¿Dónde está mi pedido?', 'pedidos'],
    ['¿La vela es de soya?', null],
]);

it('lo de adentro propone un tema solo si habla de eso, no por una palabra suelta', function () {
    expect(HelpTopics::guess('Cómo elegir la pintura', 'Deja secar 2 horas la primera mano, 4 horas la segunda y 8 horas antes de usar.'))->toBeNull()
        ->and(HelpTopics::guess('Lo que debes saber', 'Los domicilios salen a diario y la entrega tarda dos días.'))->toBe('envios');
});
