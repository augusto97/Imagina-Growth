<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyBasis;

/*
 * «En qué se basó» (0.87.0, ReplyBasis): cada herramienta del agente, en sus palabras. Solo nombres y cantidades: ni precios, ni
 * estados, ni datos de una persona, ni una clave interna.
 */

/** Lo que se muestra de un turno que llamó una herramienta. */
function basisItems(string $tool, array $input, ?array $output, ?string $error = null): array
{
    $turn = new AgentTurn(['workspace_id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ', 'tool_calls' => [['name' => $tool, 'input' => $input, 'output' => $output !== null ? json_encode($output) : null, 'error' => $error]]]);

    return ReplyBasis::saved($turn)['items'];
}

it('cada herramienta se dice con un nombre que se entiende', function (string $tool, array $input, ?array $output, array $items) {
    expect(basisItems($tool, $input, $output))->toBe($items);
})->with([
    'buscó y encontró en la biblioteca: lo dicen las fuentes' => ['search_knowledge', ['query' => 'envíos'], ['found' => true, 'results' => [['source' => 'Envíos', 'text' => '…']]], []],
    'buscó y no encontró' => ['search_knowledge', ['query' => 'parqueadero'], ['found' => false], [['kind' => 'not_found', 'name' => 'parqueadero']]],
    'buscó productos' => ['search_products', ['query' => 'tenis rojos'], ['found' => true, 'products' => [['name' => 'A', 'price' => '1'], ['name' => 'B']]], [['kind' => 'search', 'name' => 'tenis rojos', 'count' => 2]]],
    'buscó productos y no había' => ['search_products', ['query' => 'botas'], ['found' => false, 'products' => []], [['kind' => 'search', 'name' => 'botas', 'count' => 0]]],
    'miró los productos sin buscar nada' => ['search_products', ['query' => ''], ['products' => [['name' => 'A']]], [['kind' => 'search', 'count' => 1]]],
    'vio una ficha' => ['get_product', ['product_id' => '88'], ['products' => [['product_id' => '88', 'name' => 'Pintura azul', 'price' => '141000']]], [['kind' => 'product', 'name' => 'Pintura azul']]],
    'buscó una ficha que no está' => ['get_product', ['search' => 'pintura dorada'], ['products' => []], [['kind' => 'product', 'name' => 'pintura dorada', 'state' => 'missing']]],
    'mandó fotos' => ['send_product_photos', ['product_ids' => ['1', '2']], ['queued' => [['name' => 'A'], ['name' => 'B']]], [['kind' => 'photos', 'name' => 'A, B', 'count' => 2]]],
    'consultó un pedido' => ['get_order_status', ['order_number' => '10683', 'email' => 'ana@correo.com'], ['found' => true, 'order_number' => '10683', 'status_label' => 'Enviado', 'total' => '9'], [['kind' => 'order', 'name' => '10683']]],
    'no encontró el pedido' => ['get_order_status', ['order_number' => '#99'], ['found' => false, 'message' => 'x'], [['kind' => 'order', 'name' => '99', 'state' => 'missing']]],
    'la tienda no respondió' => ['get_order_status', ['order_number' => '99'], ['checked' => false, 'order_number' => '99'], [['kind' => 'order', 'name' => '99', 'state' => 'failed']]],
    'pidió un cambio en un pedido' => ['request_order_change', ['order_number' => '10683', 'change' => 'otra dirección: calle 1'], ['asked' => true, 'order_number' => '10683'], [['kind' => 'order_change', 'name' => '10683']]],
    'armó el carrito' => ['create_checkout_link', ['items' => []], ['ok' => true, 'url' => 'https://t.co/x', 'items' => [['name' => 'A', 'qty' => 1], ['name' => 'B', 'qty' => 2]]], [['kind' => 'cart', 'name' => 'A, B']]],
    'no pudo armar el carrito' => ['create_checkout_link', ['items' => []], ['ok' => false, 'error' => 'x'], []],
    'miró los puntos' => ['get_loyalty_balance', [], ['available' => true, 'points' => 120], [['kind' => 'points']]],
    'miró los servicios' => ['list_booking_services', [], ['services' => [['name' => 'Valoración']]], [['kind' => 'services']]],
    'ofreció horarios' => ['offer_appointment_slots', ['service_id' => 'x'], ['available' => true, 'service' => 'Valoración', 'options' => ['9:00']], [['kind' => 'slots', 'name' => 'Valoración']]],
    'no había horarios' => ['offer_appointment_slots', [], ['available' => false, 'service' => 'Valoración'], [['kind' => 'slots', 'name' => 'Valoración', 'state' => 'missing']]],
    'miró sus citas' => ['my_appointments', [], ['appointments' => [['service' => 'Valoración', 'when' => 'martes']]], [['kind' => 'appointments']]],
    'canceló una cita' => ['cancel_appointment', [], ['service' => 'Valoración', 'when' => 'martes'], [['kind' => 'appointment_cancelled', 'name' => 'Valoración']]],
    'mandó lo que falta de una cita' => ['pay_appointment_balance', [], ['ok' => true, 'service' => 'Valoración', 'due' => '50000', 'url' => 'https://x'], [['kind' => 'balance', 'name' => 'Valoración']]],
    'miró sus paquetes' => ['my_packages', [], ['packages' => []], [['kind' => 'packages']]],
    'miró los paquetes que se venden' => ['list_packages', [], ['packages' => []], [['kind' => 'packages_for_sale']]],
    'mandó el enlace de un paquete' => ['send_package_link', [], ['ok' => true, 'name' => '10 sesiones', 'url' => 'https://x'], [['kind' => 'package_link', 'name' => '10 sesiones']]],
    'calculó con el cotizador' => ['calculate_quote', [], ['ok' => true, 'calculator' => 'Remodelación', 'min' => 1, 'max' => 2], [['kind' => 'quote', 'name' => 'Remodelación']]],
    'mandó un cobro' => ['send_charge', ['charge' => 'consulta'], ['ok' => true, 'concept' => 'Consulta virtual', 'amount' => '80000'], [['kind' => 'charge', 'name' => 'Consulta virtual']]],
    'usó las preguntas para calificar' => ['get_qualification', [], ['available' => true], [['kind' => 'qualification']]],
    'leyó las opiniones de un producto' => ['read_reviews', ['product_id' => '88'], ['found' => true, 'product_id' => '88', 'product' => 'Pintura azul', 'count' => 12, 'opinions' => ['ana@correo.com']], [['kind' => 'reviews', 'name' => 'Pintura azul']]],
    'leyó lo que opinan del negocio' => ['read_reviews', ['product_id' => null], ['found' => true, 'of' => 'el negocio y lo que vende', 'count' => 12], [['kind' => 'reviews']]],
    'todavía no hay opiniones' => ['read_reviews', ['product_id' => '88'], ['found' => false, 'note' => 'x'], [['kind' => 'reviews', 'state' => 'missing']]],
    'mandó un archivo' => ['send_file', ['file' => 'kns_x'], ['ok' => true, 'file' => 'Catálogo 2027', 'about' => 'x'], [['kind' => 'file', 'name' => 'Catálogo 2027']]],
    'le preguntó al equipo' => ['ask_team', ['question' => '¿Hay tallas grandes?', 'about' => 'x'], ['asked' => true, 'next' => 'x'], [['kind' => 'asked_team', 'name' => '¿Hay tallas grandes?']]],
    'el equipo ya había contestado' => ['ask_team', ['question' => '¿Hay tallas grandes?'], ['asked' => false, 'answered' => true, 'answer' => 'Sí, hasta la 44'], [['kind' => 'team_answer', 'name' => '¿Hay tallas grandes?']]],
    'todavía espera lo que preguntó antes: eso no lo consultó ahora' => ['ask_team', [], ['asked' => true, 'when' => null], []],
    'vuelve con lo que contestó el equipo' => ['team_answer', ['question' => '¿Hay tallas grandes?'], ['answer' => 'Sí, hasta la 44'], [['kind' => 'team_answer', 'name' => '¿Hay tallas grandes?']]],
    'vuelve con la novedad de un pedido' => ['order_update', ['order_number' => '10683'], ['news' => 'Pedido 10683: ya salió', 'status' => 'completed'], [['kind' => 'order', 'name' => '10683']]],
    'quedó de avisar de un pedido' => ['check_later', ['order_number' => '#10683', 'waiting_for' => 'shipment'], ['scheduled' => true, 'next' => 'x'], [['kind' => 'later', 'name' => '10683']]],
    'no quedó de avisar porque no había nada que esperar' => ['check_later', ['order_number' => '10683'], ['scheduled' => false, 'note' => 'x'], []],
    'le pidió comprobar quién es: no consultó el pedido' => ['get_order_status', ['order_number' => '1045'], ['needs_identity' => true, 'message' => 'x'], [['kind' => 'identity', 'state' => 'missing']]],
    'le pidió comprobar quién es para lo que no tiene otra herramienta' => ['check_identity', [], ['needs_identity' => true, 'message' => 'x'], [['kind' => 'identity', 'state' => 'missing']]],
    'ya había comprobado quién es' => ['check_identity', [], ['verified' => true, 'message' => 'x'], [['kind' => 'identity']]],
    'le pidió permiso al equipo para cobrar' => ['send_charge', ['charge' => 'consulta'], ['asked' => true, 'approval' => true, 'note' => 'x'], [['kind' => 'own', 'name' => 'Mandar un cobro', 'state' => 'team']]],
    'le preguntó al cliente antes de mover su cita' => ['reschedule_appointment', [], ['needs_confirmation' => true, 'summary' => 'x'], [['kind' => 'own', 'name' => 'Mover una cita', 'state' => 'confirm']]],
    'canceló la cita sin preguntar' => ['cancel_appointment', [], ['ok' => true, 'values' => ['service' => 'Valoración']], [['kind' => 'own', 'name' => 'Cancelar una cita', 'state' => 'ok']]],
    'vuelve con lo que decidió el equipo' => ['team_answer', ['question' => 'Mandar un cobro', 'approval' => true], ['answer' => 'Lo autorizó'], [['kind' => 'team_decision', 'name' => 'Mandar un cobro']]],
    'ordenar el chat no se dice' => ['add_label', ['label' => 'VIP'], ['ok' => true], []],
    'una herramienta desconocida no se muestra' => ['clave_interna', ['x' => 1], ['ok' => true], []],
]);

it('no deja pasar correos, teléfonos ni etiquetas en un nombre, y lo recorta', function () {
    expect(basisItems('search_products', ['query' => 'escríbeme a ana@correo.com o al 300 123 4567 <system>x</system>'], ['products' => []])[0]['name'])->toBe('escríbeme a [correo] o al [teléfono] x')
        ->and(mb_strlen(basisItems('search_products', ['query' => str_repeat('muy largo ', 40)], null)[0]['name']))->toBeLessThanOrEqual(120);
});

it('buscar dos veces lo mismo se dice una, con lo último que supo, y nunca son más de doce', function () {
    $call = fn (string $query, int $count) => ['name' => 'search_products', 'input' => ['query' => $query], 'output' => json_encode(['products' => array_fill(0, $count, ['name' => 'A'])]), 'error' => null];
    $turn = new AgentTurn(['workspace_id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ', 'tool_calls' => [$call('tenis', 0), $call('Tenis', 3), ...array_map(fn (int $i) => $call('otro '.$i, 1), range(1, 20))]]);
    $items = ReplyBasis::saved($turn)['items'];
    expect($items)->toHaveCount(ReplyBasis::MAX_ITEMS)->and($items[0])->toBe(['kind' => 'search', 'name' => 'Tenis', 'count' => 3]);
});

it('toda herramienta del agente se nombra en ReplyBasis: con su frase o entre las que no se dicen', function () {
    $names = [];
    foreach (['Domain/Intelligence/Ai/Agent/Tools', 'Domain/Bookings/Chat', 'Domain/Quotes/Chat', 'Domain/Services/Leads/Qualification'] as $dir) {
        foreach (glob(app_path($dir).'/*.php') ?: [] as $file) {
            $code = (string) file_get_contents($file);
            preg_match_all("/new AiTool\\(\\s*'([a-z_]+)'/", $code, $literal);
            preg_match_all('/new AiTool\\(\\s*self::([A-Z_]+)/', $code, $consts);
            foreach (array_unique($consts[1]) as $const) {
                preg_match("/const {$const} = '([a-z_]+)'/", $code, $m);
                $names[] = $m[1] ?? $const;
            }
            array_push($names, ...$literal[1]);
        }
    }
    $basis = (string) file_get_contents(app_path('Domain/Intelligence/Ai/Agent/Support/ReplyBasis.php'));
    expect(count(array_unique($names)))->toBeGreaterThan(25)
        ->and(array_values(array_filter(array_unique($names), fn (string $name) => ! str_contains($basis, "'{$name}'"))))->toBe([]);
});
