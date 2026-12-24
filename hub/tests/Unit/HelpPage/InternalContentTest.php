<?php

use App\Domain\HelpPage\Support\InternalContent;
use App\Domain\HelpPage\Support\OwnContacts;

/*
 * Lo que parece interno (0.91.0, docs/diseno/casos-pqr-ayuda.md §6). Se aparta diciendo por qué, sin IA. Tan importante es lo que encuentra como lo
 * que deja pasar: si aparta «el costo del envío», nadie le hace caso.
 */

/** @return list<string> los motivos, sin repetir */
function reasons(string $text, ?OwnContacts $own = null): array
{
    return array_values(array_unique(array_column(InternalContent::find($text, $own ?? new OwnContacts), 'kind')));
}

it('aparta lo que es del negocio y no de sus clientes', function (string $kind, string $text) {
    expect(reasons($text))->toContain($kind);
})->with([
    ['cost', 'Nuestro costo es de $12.000 y lo vendemos a $30.000.'],
    ['cost', 'Precio de costo: 45.000'],
    ['cost', 'El costo de compra subió este mes.'],
    ['cost', 'A nosotros nos cuesta 8.500 la unidad.'],
    ['cost', 'El margen es del 40 %.'],
    ['cost', 'Margen de ganancia: 35%'],
    ['cost', 'Le ganamos el 20 % a cada vela.'],
    ['cost', 'La utilidad por unidad es $5.000'],
    ['cost', 'Puedes bajarle hasta el 10 % si insiste mucho.'],
    ['cost', 'Descuento máximo autorizado: 15%'],
    ['cost', 'Comisión del vendedor: 5%'],
    ['secret', 'Clave del wifi: cafe2024'],
    ['secret', 'La contraseña del panel es Admin#2026'],
    ['secret', 'Usuario: admin, clave: admin'],
    ['secret', 'PIN de la alarma: 4471'],
    ['secret', 'api key: '.'sk_'.'live_'.str_repeat('a1B2', 6)],
    ['hidden', 'No decir al cliente que la fábrica cerró.'],
    ['hidden', 'No le digas al cliente que el producto está descontinuado.'],
    ['hidden', 'Nunca menciones que somos distribuidores.'],
    ['hidden', 'Que el cliente no se entere del cambio de bodega.'],
    ['hidden', 'Este dato no es para clientes.'],
    ['internal', 'Solo para nosotros: los pagos entran los martes.'],
    ['internal', 'Uso interno'],
    ['internal', 'Nota interna: revisar el inventario.'],
    ['internal', 'Únicamente para el equipo de ventas.'],
    ['internal', 'CONFIDENCIAL. Lista de precios 2027'],
    ['supplier', 'Nuestro proveedor es Textiles del Sur.'],
    ['supplier', 'Proveedor: Importadora Andina'],
    ['supplier', 'Se lo compramos a un proveedor de Itagüí.'],
    ['supplier', "Lista de proveedores\nImpermeabilizante: Distribuidora del Norte, pedido mínimo 20 cajas."],
    ['supplier', 'Contactos de nuestros proveedores'],
    ['supplier', 'Rodillos: Ferretería Central. Brochas: proveedor de Medellín.'],
    ['supplier', 'Teléfono del proveedor de velas'],
    ['instruction', 'Dile al cliente que el envío tarda tres días.'],
    ['instruction', 'Pregúntale la talla y el color.'],
    ['instruction', 'Si el cliente insiste, pásalo con una persona.'],
    ['instruction', 'Responde siempre que sí tenemos domicilios.'],
    ['account', 'Cuenta de ahorros Bancolombia 123-456789-01'],
    ['account', 'Nequi: 300 555 1234'],
    ['account', 'CLABE 012 180 01234567890 1'],
    ['email', 'Escribe a carolina.perez@gmail.com'],
    ['phone', 'Pregunta por Carlos en el 311 555 6677.'],
    ['phone', 'Llama al +52 55 1234 5678'],
    ['blank', 'La valoración cuesta [precio de la valoración].'],
]);

it('deja pasar lo que un negocio sí les cuenta a sus clientes', function (string $text) {
    expect(reasons($text))->toBe([]);
})->with([
    'El costo del envío a Medellín es de $12.000.',
    '¿Qué costo tiene la valoración?',
    'Nuestros costos de envío dependen de la ciudad.',
    'La primera cita es sin costo.',
    'La tolerancia tiene un margen de error de 1 cm.',
    'Deja márgenes de 2 cm para imprimir.',
    'Descuento máximo por persona: 20 % en su primera compra.',
    'Gana el 10 % por cada amigo que compre.',
    '¿Olvidaste tu contraseña? Entra a Mi cuenta y toca «Olvidé mi contraseña».',
    'Tu contraseña debe tener mínimo 8 caracteres.',
    'La clave es la constancia: úsala todas las noches.',
    'El PIN es de 4 dígitos y lo eliges tú.',
    'Nunca te pediremos tu clave ni el código de tu banco. No compartas tu clave con nadie.',
    'Tus datos son confidenciales y no los compartimos.',
    'No se puede decir con exactitud cuánto tarda la aduana.',
    'Trabajamos con los mejores proveedores del país.',
    'Somos proveedores de ferreterías y constructoras.',
    '¿Quieres ser proveedor? Escríbenos.',
    'Proveedores de confianza en pinturas desde 1998.',
    '¿Quieres ser nuestro cliente mayorista? Escríbenos.',
    'Dile a un amigo y los dos reciben un cupón.',
    'Si el cliente no recibe el pedido en 8 días, le devolvemos su dinero.',
    'El cliente paga el envío de la devolución.',
    'Tenemos tallas 36 37 38 39 40 y 41.',
    'Atendemos de 8:00 a 18:00, de lunes a sábado.',
    'La promoción va del 01/12/2026 al 31/12/2026.',
    'Somos Pinturas La 14 S.A.S., NIT 900.123.456-7.',
    'El kit cuesta $1.250.000 y el de lujo $2.480.000.',
    'Tu pedido 10683 llega entre 2 y 5 días.',
    'Mide 120 x 200 x 35 cm y pesa 1.200 gramos.',
    'Para nosotros es un placer atenderte.',
    'Pide tu cita con un asesor.',
    'Mira la carta en [nuestra página](https://tienda.co/carta).',
    'Descárgala en https://drive.google.com/file/d/1a2B3c4D5e6F7g8H9i0JkLmNoPqRsTuVwXyZ123456/view',
]);

it('el correo y el teléfono de contacto del negocio no son internos; los de su equipo, sí', function () {
    $own = new OwnContacts(['hola@tienda.co'], ['573001112233'], ['marta@tienda.co'], 'CO');
    expect(reasons('Escríbenos a hola@tienda.co o al 300 111 22 33.', $own))->toBe([])
        ->and(reasons('Escríbenos al +57 300 111 2233.', $own))->toBe([])
        ->and(reasons('Habla con marta@tienda.co', $own))->toBe(['team_email'])
        ->and(reasons('Habla con otra@tienda.co', $own))->toBe(['email']);
});

it('dice qué encontró, con el pedazo del texto, y la misma cosa tiene siempre la misma marca', function () {
    $text = "¿Hacen descuentos?\nSí, tenemos el 10 % los martes. A nosotros nos cuesta 8.500, así que no le digas al cliente que hay más.";
    $found = InternalContent::find($text, new OwnContacts);
    expect(array_column($found, 'kind'))->toBe(['cost', 'hidden'])
        ->and($found[0]['text'])->toContain('nos cuesta 8.500')
        ->and($found[1]['text'])->toContain('no le digas al cliente');

    // Corregir otra parte del texto no cambia la marca; otro teléfono, sí.
    $marks = fn (string $t): array => array_column(InternalContent::find($t, new OwnContacts), 'mark');
    expect($marks('Llama a Ana al 311 555 6677, de 8 a 5.'))->toBe($marks('Puedes llamar a Ana: 3115556677.'))
        ->and($marks('Llama a Ana al 311 555 6677.'))->not->toBe($marks('Llama a Ana al 311 555 6688.'));
});

it('si después aparece otra cosa del mismo tipo, también la ve', function () {
    $own = new OwnContacts;
    $before = array_column(InternalContent::find('A nosotros nos cuestan 8.500.', $own), 'mark');
    $after = InternalContent::find('A nosotros nos cuestan 8.500. Puedes bajarle hasta el 10 %. Ah, y el grande nos costó 12.000.', $own);
    expect($before)->toHaveCount(1)
        ->and(array_column($after, 'text'))->toBe(['nos cuestan 8.500', 'Puedes bajarle hasta el 10 %', 'nos costó 12.000'])
        ->and($after[0]['mark'])->toBe($before[0])
        // La misma frase dos veces es una sola.
        ->and(InternalContent::find("Nos cuesta 8.500.\nNos cuesta 8.500.", $own))->toHaveCount(1);
});

it('muestra la frase completa, y si es muy larga la corta en una palabra y lo dice', function () {
    $text = fn (string $t): string => InternalContent::find($t, new OwnContacts)[0]['text'];
    expect($text('Se vende en 90.000. Nuestro costo es 40.000 y no se dice. Llega en dos días.'))->toBe('Nuestro costo es 40.000 y no se dice')
        ->and($text("Nos cuesta\n8.500\ny ya."))->toBe('Nos cuesta')
        ->and($text('Brochas: proveedor de Medellín.'))->toBe('proveedor de Medellín')
        ->and($text('A nosotros nos cuesta 8.500 con el transporte desde Barranquilla, la descarga en la bodega de Itagüí y el seguro.'))
        ->toBe('nos cuesta 8.500 con el transporte desde Barranquilla, la descarga en la bodega de Itagüí…');
});

it('un texto larguísimo no se queda pensando', function () {
    $start = microtime(true);
    InternalContent::find(str_repeat('El envío tarda de 2 a 5 días hábiles y no tiene costo desde 100.000 pesos. ', 2700), new OwnContacts);
    expect(microtime(true) - $start)->toBeLessThan(2.0);
});
