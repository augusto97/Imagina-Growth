<?php

use App\Domain\Onboarding\Kits\KitCatalog;
use App\Domain\Onboarding\Kits\KitText;
use Tests\Feature\Kits\Support\KitRules;

/*
 * Los oficios de «Negocio listo» (0.89.0, docs/diseno/se-mantiene-solo.md §5): cada archivo de resources/kits cumple el
 * molde y no inventa nada del negocio. Si escribes uno nuevo (resources/kits/LEEME.md), corre este archivo: dice todo lo que
 * hay que corregir y dónde.
 */

function rawKit(string $key): array
{
    return json_decode((string) file_get_contents(resource_path("kits/{$key}.json")), true, 512, JSON_THROW_ON_ERROR);
}

it('cumple el molde y no inventa nada del negocio', function (string $key) {
    $problems = KitRules::problems($key, rawKit($key));

    expect($problems)->toBe([], $problems === [] ? '' : "Corrige resources/kits/{$key}.json:\n- ".implode("\n- ", $problems));
})->with(fn () => array_map(fn (string $path): string => basename($path, '.json'), glob(__DIR__.'/../../../resources/kits/*.json') ?: []));

it('cada oficio tiene su lugar y su nombre', function () {
    $kits = KitCatalog::all();

    expect(count(array_unique(array_map(fn ($k) => $k->position, $kits))))->toBe(count($kits))
        ->and(count(array_unique(array_map(fn ($k) => KitText::name($k->name), $kits))))->toBe(count($kits));
});

it('encuentra lo que está mal y dice dónde', function (Closure $break, string $expected) {
    $raw = rawKit('clinica_dental');
    $break($raw);

    expect(implode("\n", KitRules::problems('clinica_dental', $raw)))->toContain($expected);
})->with([
    'una clave mal escrita' => [function (array &$k) {
        $k['faqs'][0]['anser'] = 'x';
    }, 'faqs[0].anser: esa clave no existe en el molde'],
    'una parte que falta' => [function (array &$k) {
        unset($k['tests']);
    }, 'falta «tests»'],
    'una palabra para buscarlo que ya lo sugiere' => [function (array &$k) {
        $k['search'][] = 'odonto';
    }, '«odonto» está dos veces'],
    'una palabra para buscarlo con tilde' => [function (array &$k) {
        $k['search'][] = 'niños';
    }, '«niños» va en minúscula y sin tildes'],
    'un precio' => [function (array &$k) {
        $k['faqs'][2]['answer'] .= ' Desde $90.000.';
    }, 'faqs[2].answer: trae «$»'],
    'una hora' => [function (array &$k) {
        $k['quick_replies'][3]['body'] = 'Te esperamos a las 8 de la mañana.';
    }, 'quick_replies[3].body: trae «8»'],
    'una marca' => [function (array &$k) {
        $k['quick_replies'][5]['body'] = 'Puedes pagar por Nequi cuando quieras.';
    }, 'nombra «nequi»'],
    'un espacio sin declarar' => [function (array &$k) {
        $k['faqs'][3]['answer'] = 'Así es el tiempo: [tiempo].';
    }, 'el espacio [tiempo] no está declarado'],
    'un espacio en mitad de la frase' => [function (array &$k) {
        $k['faqs'][5]['answer'] = 'Recibimos [pagos] todos los días.';
    }, 'el espacio [pagos] va después de dos puntos'],
    'un espacio donde nadie lo llena' => [function (array &$k) {
        $k['agent']['sections'][0]['body'][] = 'Los precios son: [precios].';
    }, 'agent.sections[0].body: aquí no se llenan los espacios'],
    'un espacio en una situación' => [function (array &$k) {
        $k['procedures'][2]['steps'][] = 'Di el precio: [precios].';
    }, 'procedures[2].steps: aquí no se llenan los espacios'],
    'una respuesta de un toque con mayúscula' => [function (array &$k) {
        $k['blanks'][2]['chips'] = ['Efectivo', 'tarjeta'];
    }, 'blanks[2].chips[0]: empieza en minúscula'],
    'una respuesta de un toque dentro de otra' => [function (array &$k) {
        $k['blanks'][2]['chips'] = ['tarjeta', 'tarjeta de crédito'];
    }, '«tarjeta» está dentro de «tarjeta de crédito»'],
    'una respuesta de un toque con otro trato' => [function (array &$k) {
        $k['blanks'][4]['chips'] = ['avísenos un día antes', 'sin costo'];
    }, 'dice «avísenos» y este agente trata de «tú»'],
    'una automatización que no existe' => [function (array &$k) {
        $k['flows'][] = 'no_existe';
    }, 'flows[6]: «no_existe» no se puede crear'],
    'una automatización de tienda' => [function (array &$k) {
        $k['flows'][] = 'abandoned_cart';
    }, '«abandoned_cart» no es para este tipo de negocio'],
    'una plantilla que no existe' => [function (array &$k) {
        $k['templates'][] = 'gal_nada';
    }, '«gal_nada» no está en la galería'],
    'una herramienta que no existe' => [function (array &$k) {
        $k['procedures'][0]['tools'][] = 'hacer_magia';
    }, '«hacer_magia» no es una herramienta'],
    'una plantilla del estudio que no existe' => [function (array &$k) {
        $k['procedures'][0]['same_as'] = ['agendar_cita'];
    }, 'procedures[0].same_as: «agendar_cita» no es una plantilla del estudio para servicios'],
    'una herramienta sin declarar' => [function (array &$k) {
        $k['procedures'][1]['steps'][] = 'Agenda con book_appointment.';
    }, 'nombra «book_appointment» y no está en sus herramientas'],
    'una herramienta en mitad de la frase' => [function (array &$k) {
        $k['procedures'][0]['steps'][4] = 'Repite el día y usa book_appointment para agendar.';
    }, 'procedures[0].steps: «book_appointment» se escribe después de «con»'],
    'una herramienta que ese negocio no usa' => [function (array &$k) {
        $k['procedures'][0]['tools'][] = 'create_checkout_link';
    }, '«create_checkout_link» queda apagada en este tipo de negocio'],
    'un dato de salud que llena la IA' => [function (array &$k) {
        $k['fields'][3]['ai_fill'] = true;
    }, 'un dato sensible (salud, creencias…) no lo llena la IA'],
    'un texto muy largo' => [function (array &$k) {
        $k['labels'][0]['name'] = str_repeat('Urgencia ', 5);
    }, 'labels[0].name: es muy largo'],
    'otro trato' => [function (array &$k) {
        $k['quick_replies'][5]['body'] = 'Hola, ¿pudo revisar su plan de tratamiento?';
    }, 'dice «su» y este agente trata de «tú»'],
    'para quién es, con un solo ejemplo' => [function (array &$k) {
        $k['examples'] = 'Consultorios de odontología.';
    }, 'examples: nombra dos o más negocios de ese oficio'],
    'una palabra nuestra' => [function (array &$k) {
        $k['summary'] = 'Convierte cada lead en un paciente y agenda la cita.';
    }, 'dice «lead»'],
    'algo de un solo país en el texto común' => [function (array &$k) {
        $k['labels'][0]['when'] = 'Pregunta si lo atienden por su EPS.';
    }, 'clinica_dental · labels[0].when: nombra «EPS», que no existe en todos los países: va solo en «co»'],
    'algo de otro país' => [function (array &$k) {
        $k['labels'][0]['mx']['when'] = 'Pide la factura con su RIF.';
    }, 'clinica_dental (MX) · labels[0].when: nombra «RIF», que no existe en todos los países: va solo en «ve»'],
    'solo falla en un país' => [function (array &$k) {
        $k['faqs'][4]['mx']['answer'] = 'Desde $800 pesos.';
    }, 'clinica_dental (MX) · faqs[4].answer: trae «$»'],
    'una palabra de un país que no se usa' => [function (array &$k) {
        $k['mx']['words'] = ['parqueadero de motos' => 'estacionamiento'];
    }, 'mx.words: «parqueadero de motos» no aparece'],
]);

it('distingue una marca de una palabra que se escribe igual', function (string $text, bool $brand) {
    $raw = rawKit('clinica_dental');
    $raw['quick_replies'][5]['body'] = $text;

    expect(str_contains(implode("\n", KitRules::problems('clinica_dental', $raw)), 'las marcas y las ciudades'))->toBe($brand);
})->with([
    'la tarjeta' => ['Puedes pagar con tarjeta Visa cuando quieras.', true],
    'el permiso para viajar' => ['¿Necesitas el certificado para una visa?', false],
    'la transportadora' => ['Te lo mandamos por Envía mañana mismo.', true],
    'el verbo' => ['¿A qué correo se envía la factura?', false],
    'un cargo' => ['Coordinadora de la sede: pregunta por ella.', false],
]);

it('cambia las palabras del país sin tocar los espacios ni las herramientas', function () {
    $raw = ['name' => 'Arriendos', 'vertical' => 'real_estate', 'blanks' => [], 'faqs' => [
        ['question' => '¿Qué piden para el arriendo?', 'answer' => 'Para el arriendo: [arriendo]. Arriendo desde un año.', 've' => ['question' => '¿Qué piden para alquilar?'],
            'co' => ['question' => '¿Qué piden para arrendar?']],
    ], 'procedures' => [['key' => 'arriendo', 'name' => 'Arriendo', 'trigger' => 'x', 'steps' => ['Pide arriendo_tool y habla del arriendo.'], 'tools' => ['arriendo_tool']]],
        'mx' => ['words' => ['arriendo' => 'renta', 'el arriendo' => 'la renta', 'del arriendo' => 'de la renta']]];

    $mx = KitCatalog::fromArray('x', $raw, 'MX');
    $ve = KitCatalog::fromArray('x', $raw, 'VE');
    $co = KitCatalog::fromArray('x', $raw, 'CO');
    $pe = KitCatalog::fromArray('x', $raw, 'PE');

    expect($mx->faqs[0]['answer'])->toBe('Para la renta: [arriendo]. Renta desde un año.')
        ->and($mx->procedures[0]['steps'])->toBe('1. Pide arriendo_tool y habla de la renta.')
        ->and($mx->procedures[0]['key'])->toBe('arriendo')
        ->and($mx->procedures[0]['tools'])->toBe(['arriendo_tool'])
        ->and($ve->faqs[0]['question'])->toBe('¿Qué piden para alquilar?')
        ->and($ve->faqs[0]['answer'])->toBe('Para el arriendo: [arriendo]. Arriendo desde un año.')
        ->and($co->faqs[0]['question'])->toBe('¿Qué piden para arrendar?')
        // Los demás países leen el texto común.
        ->and($pe->faqs[0]['question'])->toBe('¿Qué piden para el arriendo?');
});

it('quien revisa los pasos los lee sin el nombre de las herramientas', function () {
    expect(KitText::forPerson("1. Busca horarios con offer_appointment_slots y ofrece dos.\n2. Agenda con book_appointment."))->toBe("1. Busca horarios y ofrece dos.\n2. Agenda.")
        ->and(KitText::forPerson('Pregunta con calma y con [pagos].'))->toBe('Pregunta con calma y con [pagos].');
});

it('llena los espacios en una línea y deja con nombre los que faltan', function () {
    $labels = ['pagos' => 'Formas de pago', 'precios' => 'Precios desde'];
    $values = ['pagos' => "Efectivo\nTarjeta.\n\nTransferencia."];

    expect(KitText::fill('Puedes pagar así: [pagos]. Y cuesta: [precios].', $values, $labels))->toBe('Puedes pagar así: Efectivo; Tarjeta; Transferencia. Y cuesta: [Precios desde].')
        // Si el dato empieza la frase, va con mayúscula; después de dos puntos, como se escribió.
        ->and(KitText::fill('[pagos]. Y así: [pagos]. [pagos]', ['pagos' => 'efectivo y tarjeta.'], $labels))->toBe('Efectivo y tarjeta. Y así: efectivo y tarjeta. Efectivo y tarjeta')
        ->and(KitText::missing($values, 'a [pagos]', null, 'b [precios] [precios]'))->toBe(['precios'])
        ->and(KitText::name('Cita para un Niño'))->toBe(KitText::name('citas para un NIÑO.'));
});
