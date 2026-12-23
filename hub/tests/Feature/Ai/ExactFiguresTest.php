<?php

declare(strict_types=1);

use App\Domain\Inbox\Premium\ComposerRewrite;
use App\Domain\Inbox\Support\ProductPhotos;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyGuard;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Features\Analyst\WeeklyAnalyst;
use App\Domain\Intelligence\Ai\Support\NarrativeWriter;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Messaging\Comments\CommentDraft;
use App\Domain\Services\Leads\Qualification\Qualification;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;

/*
 * Cifras exactas en todo lo que lee un cliente (0.75.0): ni precios redondeados, ni porcentajes que salen de un stock, ni
 * promociones o montos en letras sin respaldo, ni regateos aceptados. El redondeo queda para los informes.
 */

/** Lo que sabe el negocio: un producto de $239.000 con 4 unidades, el envío y su ficha. */
function exactFacts(): array
{
    return [
        ['products' => [['name' => 'Silla Eames', 'price' => '239000', 'stock' => 4, 'price_formatted' => '$ 239.000', 'measures' => '3x2 m']]],
        'ficha' => 'Horario de 8 a 18. Envío: $15.000; gratis desde $150.000. Descuento del 10 al 15 % en tapetes. Garantía de 12 meses. Instalación: 80 mil.',
    ];
}

it('acepta lo que está en los hechos, escrito como sea', function (string $text) {
    expect(app(NumberValidator::class)->exact($text, exactFacts())->unknown)->toBe([]);
})->with([
    'La silla cuesta $239.000.', '239.000 COP', '$239.000,00', 'Vale 239 mil pesos.', 'Son 239k.', 'Vale doscientos treinta y nueve mil pesos.',
    'Quedan 4 unidades.', 'El envío cuesta $15.000 y es gratis desde $150.000.', 'Hay 10 % de descuento en tapetes.', 'Hasta un quince por ciento en tapetes.',
    'La instalación vale $80.000.', 'La instalación vale ochenta mil pesos.', 'Tiene garantía de 12 meses.', 'Mide 3x2 m.',
    // No son cifras ni promesas.
    '¡Mil gracias por escribirnos!', 'Es 100 % algodón.', 'No manejamos 2x1.', 'No tenemos descuento de mitad de precio.', 'Es un TV 4K.',
    'Tenemos dos o tres opciones para ti.', 'Te esperamos el 12 de enero de 2027 a las 3:30 pm.', 'Abrimos en 2020.',
]);

it('rechaza un monto redondeado, un porcentaje o una promoción que nadie fijó', function (string $text) {
    expect(app(NumberValidator::class)->exact($text, exactFacts())->ok())->toBeFalse();
})->with([
    'Cuesta $200.000.', 'Cuesta $240.000.', 'Cuesta $239.500.', 'Cuesta $230 mil.', 'Cuesta $239.', 'Vale 0,24 millones.', 'El envío cuesta $20.000.',
    'Te lo dejo en 200 mil.', 'Te lo dejo en 200k.', 'Te lo dejo en 200 lucas.', 'Te lo dejo en doscientos mil pesos.', 'Te lo dejo en doscientos treinta mil.',
    'Cuesta un millón doscientos mil.', 'Vale 2000 pesos.', 'La silla cuesta 2000.',
    // El stock (4) y los meses de garantía (12) no son porcentajes.
    'Te doy un 4 % de descuento.', 'Te doy un 12% de descuento.', 'Te doy cincuenta por ciento de descuento.', 'Te lo dejo con el 100 % de descuento.',
    'Tenemos 2x1.', 'Tenemos 2 por 1.', 'Es dos por uno.', 'Lleva 2 y paga 1.', 'Paga 2 y lleva 3.', 'Promo 3x2 en sillas.', 'Te la dejo a mitad de precio.',
]);

it('una hora o una fecha de los hechos no respalda una cantidad (0.84.0)', function () {
    $facts = [
        'horario' => 'Lunes a viernes de 9:00 a. m. a 6:00 p. m. En festivos no se atiende.', 'ahora' => '2026-12-23T15:40:00-05:00',
        'paquete' => ['left' => 'Te quedan 3 de 5.', 'expires' => 'Vence el 21 de marzo.'], 'entrega' => 'Llega en 8 días hábiles.', 'duracion_horas' => 12,
    ];
    $unknown = fn (string $text): array => app(NumberValidator::class)->exact($text, $facts)->unknown;
    foreach (['Abrimos de 9 a 6.', 'Te esperamos a las 9 de la mañana.', 'Mañana de 9 a 6, sin parar.', 'Te quedan 3 de 5 horas.', 'Vence el 21 de marzo.', 'Vence el 21.', 'Llega en 8 días.', 'Dura 12 horas.', 'Hoy estamos hasta las 6.'] as $text) {
        expect($unknown($text))->toBe([], $text);
    }
    foreach (['Te quedan 9 horas.', 'Hay 6 cupos.', 'Vence en 21 días.', 'Tienes 9 sesiones más.', 'Quedan 23 unidades.', 'Llega en 15 días.', 'Faltan 40 minutos.'] as $text) {
        expect($unknown($text))->not->toBe([], $text);
    }
});

it('los informes siguen redondeando: es otra regla', function () {
    $v = app(NumberValidator::class);
    expect($v->validate('Vendiste cerca de $240.000.', ['ventas' => 239000])->ok())->toBeTrue()
        ->and($v->exact('Vendiste cerca de $240.000.', ['ventas' => 239000])->ok())->toBeFalse();
});

it('el agente no acepta el precio que propone el cliente, pero sí sus cantidades y medidas', function () {
    $guard = app(ReplyGuard::class);
    $search = ['name' => 'search_products', 'input' => [], 'output' => ['found' => true, 'products' => [['name' => 'Silla', 'price' => '239000', 'stock' => 4]]], 'error' => null];
    $customer = ['¿Me la dejas en 200? O en 200 mil. Quiero 40.', '¿Tienen 2x1?', 'También necesito una valla de 3x2'];

    foreach (['Listo, te la dejo en 200.', 'Listo, te la dejo en 200 mil.', 'Va, te queda en 200k.', 'Te la dejo en doscientos pesos.', 'Sí, tenemos 2x1.', 'Te hago el 40 % de descuento.', 'Te queda en $240.000.'] as $reply) {
        expect($guard->check($reply, [$search], [], $customer)['ok'])->toBeFalse($reply);
    }
    foreach (['Anoto 40 para ti. La silla cuesta $239.000.', 'Son 40 sillas a 239 mil cada una.', 'Quedan 4 unidades.', 'Para tu valla de 3x2, ¿qué material prefieres?'] as $reply) {
        expect($guard->check($reply, [$search], [], $customer)['unknown'])->toBe([], $reply);
    }
    // El total que ya calculó la herramienta.
    $cart = ['name' => 'create_checkout_link', 'input' => [], 'output' => ['ok' => true, 'subtotal' => '478000'], 'error' => null];
    expect($guard->check('Las 2 sillas quedan en $478.000.', [$search, $cart], [], $customer)['ok'])->toBeTrue();
});

it('un mensaje a un cliente se corrige con cifras exactas y no toma su regateo como precio', function () {
    $this->ws = $this->workspaceFor($this->userWith2fa());
    $facts = ['producto' => 'Silla', 'precio' => 239000, 'cliente_dijo' => '¿me la dejas en 200 mil?'];
    $request = AiRequest::ask($this->ws->id, 'reactivation', 'Escribes a un cliente.', 'Hechos: '.json_encode($facts));
    $ai = FakeAiGateway::install()->reply('Te la dejo en 200 mil.')->reply('La silla cuesta $239.000.');

    $result = app(NarrativeWriter::class)->write($request, $facts, fn () => 'plantilla', exact: true, moneyFacts: ['precio' => 239000]);
    expect($result->text)->toBe('La silla cuesta $239.000.')
        ->and($result->validation['attempts'][0]['unknown'])->toBe(['200 mil'])
        ->and(end($ai->requests)['request']->messages[2]['content'])->toContain('sin redondear');
});

it('la respuesta a un comentario y la ayuda para redactar tampoco cambian el precio', function () {
    $comment = app(CommentDraft::class);
    expect($comment->problems('Cuesta $240.000 😊', ['Silla Eames a $239.000']))->not->toBe([])
        ->and($comment->problems('¡Tenemos 2x1!', ['Silla Eames a $239.000']))->not->toBe([])
        ->and($comment->problems('Cuesta $239.000 😊', ['Silla Eames a $239.000']))->toBe([]);
    $rewrite = app(ComposerRewrite::class);
    expect($rewrite->problems('Te sale en 239 mil', 'Te sale en $240.000'))->not->toBe([])
        ->and($rewrite->problems('sale en 239.000', 'El valor es de $239.000.'))->toBe([]);
});

it('en México la IA escribe y lee los precios como allá: miles con coma y centavos con punto (0.78.0)', function () {
    $user = $this->userWith2fa();
    $ws = $this->workspaceFor($user);
    $ws->forceFill(['country' => 'MX', 'currency' => 'MXN', 'locale' => 'es-MX'])->save();
    app(CurrentWorkspace::class)->run($ws, fn () => WorkspaceLocale::run($ws, function () use ($ws) {
        $prompt = app(PromptBuilder::class)->system($ws, AgentSettings::current($ws->id));
        expect($prompt)->toContain('$1,250.50')->not->toContain('$17.000')
            ->and(WeeklyAnalyst::system())->toContain('$1,234,567')->toContain('12.5 %')->not->toContain('$1.234.567')
            ->and(Money::format('1250.5', 'MXN'))->toBe('$1,250.50')->and(ProductPhotos::money('1250', 'MXN'))->toBe('$1,250.00 MXN');

        $v = app(NumberValidator::class);
        $facts = [['price' => '1250', 'stock' => 4, 'ficha' => 'Envío: $1.500 a toda la República. Taller: $2,400.']];
        foreach (['Cuesta $1,250.', 'Cuesta $1,250.00.', 'Son $1,250 MXN.', 'El envío cuesta $1,500.', 'El taller vale $2,400.00.'] as $ok) {
            expect($v->exact($ok, $facts)->unknown)->toBe([], $ok)->and($v->validate($ok, $facts)->unknown)->toBe([], $ok);
        }
        // «$1.250» allá es un peso con veinticinco: no sale.
        foreach (['Cuesta $1.250.', 'Cuesta $1,300.', 'Cuesta $1,250.90.'] as $bad) {
            expect($v->exact($bad, $facts)->ok())->toBeFalse($bad);
        }
        expect($v->validate('Vendiste $1,232,100 (2.1× más).', ['ventas' => 1232100, 'veces' => 2.1])->unknown)->toBe([])
            ->and(NumberValidator::parse('1,232,100.50'))->toBe([1232100.5, 2])->and(Qualification::numbersIn('Tengo $20,000 o 1.5 millones'))->toBe([20000.0, 1500000.0]);
    }));
    // Fuera de México no cambia nada.
    expect(app(CurrentWorkspace::class)->run($ws, fn () => app(PromptBuilder::class)->system($ws, AgentSettings::current($ws->id))))->toContain('$17.000')
        ->and(Money::format('1250.5', 'MXN'))->toBe('$1.250,50')->and(NumberValidator::parse('2.500'))->toBe([2500.0, 0]);
});
