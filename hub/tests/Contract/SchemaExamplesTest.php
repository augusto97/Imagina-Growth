<?php

use App\Domain\Messaging\Comments\ReplyToComment;
use App\Domain\Messaging\Support\MessageEvents;
use App\Ingest\Schema\BrowserEvents;
use App\Ingest\Schema\SchemaRegistry;

/*
 * Pruebas de contrato (hub/CLAUDE.md §17): cada esquema acepta sus ejemplos
 * válidos y rechaza los inválidos. El connector y el tracker validan sus
 * eventos reales contra estos mismos archivos.
 */

function schemaFiles(): array
{
    $files = glob(dirname(__DIR__, 2).'/resources/schemas/events/*.json');

    return array_values(array_filter($files, fn ($f) => ! str_starts_with(basename($f), '_')));
}

it('cada esquema de evento acepta sus examples y rechaza sus x-invalid-examples', function (string $file) {
    $registry = app(SchemaRegistry::class);
    $schema = json_decode(file_get_contents($file));
    $event = basename($file, '.json');
    $name = $event === 'custom' ? 'custom.prueba' : $event;

    expect($schema->examples ?? [])->not->toBeEmpty("{$event} no tiene ejemplos válidos");
    expect($schema->{'x-invalid-examples'} ?? [])->not->toBeEmpty("{$event} no tiene ejemplos inválidos");

    foreach ($schema->examples as $i => $example) {
        expect($registry->validateProperties($name, $example))->toBeNull("{$event} ejemplo válido #{$i}");
    }
    foreach ($schema->{'x-invalid-examples'} as $i => $example) {
        expect($registry->validateProperties($name, $example))->not->toBeNull("{$event} ejemplo inválido #{$i} pasó");
    }
})->with(fn () => array_combine(array_map('basename', schemaFiles()), schemaFiles()));

it('el ejemplo completo de sobre es válido', function () {
    $example = json_decode(file_get_contents(resource_path('schemas/events/_envelope.example.json')));
    $registry = app(SchemaRegistry::class);
    expect($registry->validateEnvelope($example))->toBeNull()
        ->and($registry->validateProperties($example->event, $example->properties))->toBeNull();
});

it('un evento de navegador con correo o teléfono no pasa el sobre (eventos.md §2)', function () {
    $example = json_decode(file_get_contents(resource_path('schemas/events/_envelope.example.json')));
    $example->source->type = 'browser';
    expect(app(SchemaRegistry::class)->validateEnvelope($example))->not->toBeNull();
    $example->identity->email = null;
    $example->identity->phone = null;
    expect(app(SchemaRegistry::class)->validateEnvelope($example))->toBeNull();
});

it('el sobre rechaza campos desconocidos, versión distinta e IDs mal formados', function (string $path, mixed $value) {
    $example = json_decode(file_get_contents(resource_path('schemas/events/_envelope.example.json')), true);
    data_set($example, $path, $value);
    expect(app(SchemaRegistry::class)->validateEnvelope(json_decode(json_encode($example))))->not->toBeNull();
})->with([
    ['schema_version', SchemaRegistry::VERSION + 1],
    ['event_id', 'no-es-uuid'],
    ['source.site_id', 'st_123'],
    ['source.type', 'otro'],
    ['identity.cedula', '123'],
    ['extra', true],
    ['occurred_at', 'ayer'],
]);

it('conoce el catálogo de eventos de eventos.md §4', function () {
    $registry = app(SchemaRegistry::class);
    expect($registry->isKnownEvent('order.paid'))->toBeTrue()
        ->and($registry->isKnownEvent('catalog.category_deleted'))->toBeTrue()
        ->and($registry->isKnownEvent('custom.cotizacion_vista'))->toBeTrue()
        ->and($registry->isKnownEvent('order.inventado'))->toBeFalse()
        ->and(count($registry->knownEvents()))->toBeGreaterThanOrEqual(42);
});

it('v8: lead.created acepta los orígenes de la captación sin tienda y un sobre v7 sigue valiendo', function (string $origin) {
    $registry = app(SchemaRegistry::class);
    $props = (object) ['lead_id' => 'ld_01JG', 'origin' => $origin, 'service' => null, 'score' => 20, 'temperature' => 'cold',
        'channel' => null, 'form_id' => null, 'value' => null, 'currency' => null];
    expect($registry->validateProperties('lead.created', $props))->toBeNull();

    foreach ([7, 8] as $version) {
        $example = json_decode(file_get_contents(resource_path('schemas/events/_envelope.example.json')), true);
        $example['schema_version'] = $version;
        expect($registry->validateEnvelope(json_decode(json_encode($example))))->toBeNull("el sobre v{$version} debe valer");
    }
})->with(['landing', 'meta_lead_ads', 'google_lead_form', 'linkedin_lead_form']);

it('v9: el navegador puede contar lo que se ve y se toca de las recomendaciones y los banners', function () {
    $registry = app(SchemaRegistry::class);
    foreach (['recommendation.viewed', 'recommendation.clicked', 'banner.viewed', 'banner.clicked'] as $event) {
        expect($registry->isKnownEvent($event))->toBeTrue()
            ->and(BrowserEvents::allows($event))->toBeTrue();
    }
    expect($registry->validateProperties('recommendation.clicked', (object) ['kind' => 'trending', 'product_id' => '88', 'position' => 1]))->toBeNull()
        ->and($registry->validateProperties('recommendation.clicked', (object) ['kind' => 'trending', 'product_id' => '88', 'position' => 0]))->not->toBeNull()
        ->and($registry->validateProperties('banner.viewed', (object) ['banner_id' => 'bn_01JG2M7Q', 'placement' => 'top']))->toBeNull()
        ->and($registry->validateProperties('banner.viewed', (object) ['banner_id' => '01JG2M7Q', 'placement' => 'top']))->not->toBeNull();

    // El tracker de la 0.30.0 envía la 9; un sobre de la 8 o anterior sigue valiendo.
    foreach ([4, 8, 9] as $version) {
        $example = json_decode(file_get_contents(resource_path('schemas/events/_envelope.example.json')), true);
        $example['schema_version'] = $version;
        expect($registry->validateEnvelope(json_decode(json_encode($example))))->toBeNull("el sobre v{$version} debe valer");
    }
});

it('v10: los message.* aceptan Messenger, Instagram y todos los orígenes del hub, y un sobre v9 sigue valiendo', function () {
    $registry = app(SchemaRegistry::class);
    $files = glob(resource_path('schemas/events/message.*.json'));
    expect($files)->toHaveCount(11);

    // Una sola fuente de verdad: los once esquemas usan las listas de MessageEvents.
    foreach ($files as $file) {
        $schema = json_decode((string) file_get_contents($file), true);
        expect($schema['properties']['channel']['enum'])->toBe(MessageEvents::CHANNELS, basename($file))
            ->and($schema['properties']['source_type']['enum'])->toBe(MessageEvents::SOURCE_TYPES, basename($file));
    }

    // El estado de una respuesta a un comentario de Instagram (C12) y de un mensaje de Messenger ya no se rechaza.
    foreach (['instagram', 'messenger'] as $channel) {
        $props = (object) ['message_id' => 'msg_01JH', 'channel' => $channel, 'kind' => 'service', 'source_type' => 'comment_reply', 'provider' => 'meta_'.$channel];
        expect($registry->validateProperties('message.sent', $props))->toBeNull()
            ->and($registry->validateProperties('message.delivered', $props))->toBeNull();
    }
    // El chat de la web sigue fuera: no emite message.* (MessageEvents lo salta).
    expect($registry->validateProperties('message.sent', (object) ['message_id' => 'msg_01JH', 'channel' => 'web', 'kind' => 'service', 'source_type' => 'inbox']))->not->toBeNull();

    foreach ([6, 9, 10] as $version) {
        $example = json_decode((string) file_get_contents(resource_path('schemas/events/_envelope.example.json')), true);
        $example['schema_version'] = $version;
        expect($registry->validateEnvelope(json_decode((string) json_encode($example))))->toBeNull("el sobre v{$version} debe valer");
    }
});

it('v10: todo sourceType que escribe el hub está en MessageEvents::SOURCE_TYPES', function () {
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $code = (string) file_get_contents($file->getPathname());
        if (preg_match_all("/sourceType:\\s*'([a-z_]+)'/", $code, $m) > 0) {
            foreach ($m[1] as $source) {
                $found[$source][] = basename($file->getPathname());
            }
        }
    }
    $found['comment_reply'][] = 'ReplyToComment';

    expect(array_keys($found))->not->toBeEmpty();
    foreach ($found as $source => $where) {
        expect(in_array($source, MessageEvents::SOURCE_TYPES, true))->toBeTrue("{$source} (".implode(', ', array_unique($where)).') no está en MessageEvents::SOURCE_TYPES');
    }
    expect(MessageEvents::SOURCE_TYPES)->toContain(ReplyToComment::SOURCE);
});

it('v11: lead.stage_changed lleva el embudo (pipeline_id) y un sobre v10 sigue valiendo', function () {
    $registry = app(SchemaRegistry::class);
    $props = (object) ['lead_id' => 'lea_01JH', 'from' => 'new', 'to' => 'qualified', 'by' => 'ai', 'pipeline_id' => 'lpl_01JE'];
    expect($registry->validateProperties('lead.stage_changed', $props))->toBeNull();
    // Sin el embudo también vale: los eventos de antes de la v11 no lo traen.
    unset($props->pipeline_id);
    expect($registry->validateProperties('lead.stage_changed', $props))->toBeNull();

    foreach ([6, 9, 10, 11] as $version) {
        $example = json_decode((string) file_get_contents(resource_path('schemas/events/_envelope.example.json')), true);
        $example['schema_version'] = $version;
        expect($registry->validateEnvelope(json_decode((string) json_encode($example))))->toBeNull("el sobre v{$version} debe valer");
    }
});

it('v12: las renovaciones de una suscripción traen su pedido y el enlace para pagarla, y un sobre v11 sigue valiendo', function () {
    $registry = app(SchemaRegistry::class);
    $base = ['subscription_id' => '700', 'status' => 'on-hold', 'total' => '89000.00', 'currency' => 'COP', 'customer_ref' => 'wc:77', 'parent_order_id' => '690'];
    $failed = (object) ($base + ['renewal_order_id' => '1302', 'pay_url' => 'https://tienda.co/finalizar-compra/order-pay/1302/?pay_for_order=true&key=wc_order_x']);
    expect($registry->validateProperties('subscription.renewal_failed', $failed))->toBeNull()
        ->and($registry->validateProperties('subscription.renewed', (object) ($base + ['status' => 'active', 'renewal_order_id' => '1301'])))->toBeNull()
        // Sin el pedido ni el enlace también vale: los eventos de antes de la v12 no los traen.
        ->and($registry->validateProperties('subscription.renewal_failed', (object) $base))->toBeNull()
        ->and($registry->validateProperties('subscription.renewal_failed', (object) ($base + ['renewal_order_id' => null, 'pay_url' => null])))->toBeNull()
        // El enlace solo por https; y el enlace de pago no es parte de una renovación pagada.
        ->and($registry->validateProperties('subscription.renewal_failed', (object) ($base + ['pay_url' => 'http://tienda.co/order-pay/1302/'])))->not->toBeNull()
        ->and($registry->validateProperties('subscription.renewed', (object) ($base + ['pay_url' => 'https://tienda.co/order-pay/1302/'])))->not->toBeNull();

    foreach ([6, 11, 12] as $version) {
        $example = json_decode((string) file_get_contents(resource_path('schemas/events/_envelope.example.json')), true);
        $example['schema_version'] = $version;
        expect($registry->validateEnvelope(json_decode((string) json_encode($example))))->toBeNull("el sobre v{$version} debe valer");
    }
});

it('v15: catalog.product_upserted lleva el GTIN (solo dígitos, 8 a 14) y un sobre v14 sigue valiendo', function () {
    $registry = app(SchemaRegistry::class);
    $base = ['product_id' => '88', 'type' => 'simple', 'name' => 'Pintura Azul', 'price' => '150000.00', 'stock_status' => 'instock',
        'status' => 'publish', 'hash' => '9f2c1a7b3d4e5f60'];
    foreach (['12345678', '7702011012345', '00012345678905'] as $gtin) {
        expect($registry->validateProperties('catalog.product_upserted', (object) ($base + ['gtin' => $gtin])))->toBeNull("GTIN {$gtin}");
    }
    // Sin el GTIN o con null también vale: un plugin anterior a la 0.1.19 no lo envía.
    expect($registry->validateProperties('catalog.product_upserted', (object) $base))->toBeNull()
        ->and($registry->validateProperties('catalog.product_upserted', (object) ($base + ['gtin' => null])))->toBeNull();
    foreach (['1234567', '123456789012345', '7702-011012345', 'ABC12345678', '', 7702011012345] as $bad) {
        expect($registry->validateProperties('catalog.product_upserted', (object) ($base + ['gtin' => $bad])))->not->toBeNull('GTIN '.json_encode($bad));
    }

    foreach ([9, 13, 14, 15] as $version) {
        $example = json_decode((string) file_get_contents(resource_path('schemas/events/_envelope.example.json')), true);
        $example['schema_version'] = $version;
        expect($registry->validateEnvelope(json_decode((string) json_encode($example))))->toBeNull("el sobre v{$version} debe valer");
    }
});

it('v16: click_ids lleva el clic de LinkedIn (li_fat_id) en el contexto y en los toques, y un sobre v15 sigue valiendo', function () {
    $registry = app(SchemaRegistry::class);
    $load = fn () => json_decode((string) file_get_contents(resource_path('schemas/events/_envelope.example.json')), true);
    $click = '8c9e1a7f-2b4d-4e3a-9f10-1234567890ab';

    $example = $load();
    $example['schema_version'] = 16;
    $example['context']['click_ids'] = ['li_fat_id' => $click];
    $example['context']['utm'] = ['source' => 'linkedin', 'medium' => 'paid_social'];
    $example['context']['last_touch'] = ['click_ids' => ['li_fat_id' => $click], 'landing' => 'https://tienda.co/servicios'];
    expect($registry->validateEnvelope(json_decode((string) json_encode($example))))->toBeNull();

    // Un clic de más de 500 caracteres o una clave que no está en el contrato no valen.
    $long = $example;
    $long['context']['click_ids']['li_fat_id'] = str_repeat('a', 501);
    expect($registry->validateEnvelope(json_decode((string) json_encode($long))))->not->toBeNull();
    $unknown = $example;
    $unknown['context']['click_ids']['li_xyz'] = 'abc';
    expect($registry->validateEnvelope(json_decode((string) json_encode($unknown))))->not->toBeNull();

    foreach ([9, 15, 16] as $version) {
        $old = $load();
        $old['schema_version'] = $version;
        expect($registry->validateEnvelope(json_decode((string) json_encode($old))))->toBeNull("el sobre v{$version} debe valer");
    }
});

it('v17: form.submitted trae todas las respuestas con su pregunta, y el hub anuncia la última versión que acepta', function () {
    $registry = app(SchemaRegistry::class);
    $versions = json_decode((string) file_get_contents(resource_path('schemas/events/_envelope.json')), true)['properties']['schema_version']['enum'];
    expect(max($versions))->toBe(SchemaRegistry::VERSION);

    $base = ['form_plugin' => 'fluentforms', 'form_id' => '3', 'fields' => (object) []];
    $answer = ['key' => 'tipo', 'question' => '¿Qué tipo de inmueble es?', 'answer' => 'Casa campestre'];
    $check = fn (array $more) => $registry->validateProperties('form.submitted', json_decode((string) json_encode($base + $more)));
    expect($check([]))->toBeNull('un plugin de antes, sin answers')
        ->and($check(['answers' => [$answer]]))->toBeNull()
        ->and($check(['answers' => [['question' => 'Sin clave', 'answer' => 'x']]]))->not->toBeNull()
        ->and($check(['answers' => array_fill(0, 41, $answer)]))->not->toBeNull()
        ->and($check(['answers' => [['answer' => str_repeat('a', 2001)] + $answer]]))->not->toBeNull();
});

it('v19: la foto de un pedido editado, el texto de una reseña y el motivo «el pedido se cerró»', function () {
    $registry = app(SchemaRegistry::class);
    $check = fn (string $event, array $props) => $registry->validateProperties($event, json_decode((string) json_encode($props)));
    $order = $this->orderSnapshot(['order_id' => '1234']);

    expect($check('order.updated', ['order_id' => '1234', 'reason' => 'edited', 'order' => $order]))->toBeNull()
        ->and($check('order.updated', ['order_id' => '1234', 'reason' => 'review', 'order' => $order]))->toBeNull()
        ->and($check('order.updated', ['order_id' => '1234', 'reason' => 'edited']))->not->toBeNull('sin foto no dice nada')
        ->and($check('order.updated', ['order_id' => '1234', 'reason' => 'otro', 'order' => $order]))->not->toBeNull();
    // Borrar un pedido va con el evento de siempre: lo entiende un hub anterior.
    expect($check('order.status_changed', ['order_id' => '1234', 'from' => 'processing', 'to' => 'trash']))->toBeNull();

    $review = ['product_id' => '88', 'rating' => 5, 'review_id' => '901', 'status' => 'spam'];
    expect($check('review.submitted', $review))->toBeNull('un plugin de antes, sin el texto')
        ->and($check('review.submitted', $review + ['body' => 'Muy buena', 'author_name' => 'Ana Ruiz']))->toBeNull()
        ->and($check('review.submitted', $review + ['author_email' => 'ana@ejemplo.com']))->not->toBeNull()
        ->and($check('review.updated', $review + ['body' => 'Muy buena', 'author_name' => 'Ana Ruiz']))->toBeNull()
        ->and($check('review.updated', ['product_id' => '88', 'rating' => 5, 'review_id' => '901']))->not->toBeNull('sin el estado no dice nada');
});

it('v20: una cita que se pagó antes y la que se cancela porque devolvieron el pago', function () {
    $registry = app(SchemaRegistry::class);
    $check = fn (string $event, array $props) => $registry->validateProperties($event, json_decode((string) json_encode($props)));
    $booked = ['appointment_id' => 'ap_1', 'service_id' => 'bs_1', 'starts_at' => '2027-01-07T20:00:00Z', 'duration_min' => 60, 'location' => 'whatsapp', 'channel' => 'agent'];

    expect($check('appointment.booked', $booked))->toBeNull('sin precio')
        ->and($check('appointment.booked', $booked + ['paid' => true, 'price' => '80000.00', 'currency' => 'COP']))->toBeNull()
        ->and($check('appointment.booked', $booked + ['paid' => 'sí']))->not->toBeNull()
        ->and($check('appointment.booked', $booked + ['price' => '$80.000']))->not->toBeNull()
        ->and($check('appointment.cancelled', ['appointment_id' => 'ap_1', 'by' => 'system', 'reason' => 'refunded']))->toBeNull();
});

it('v23: una cita que se reservó con un anticipo y el saldo que se pagó después, con enlace o en el negocio', function () {
    $registry = app(SchemaRegistry::class);
    $check = fn (string $event, array $props) => $registry->validateProperties($event, json_decode((string) json_encode($props)));
    $booked = ['appointment_id' => 'ap_1', 'service_id' => 'bs_1', 'starts_at' => '2027-01-07T20:00:00Z', 'duration_min' => 60, 'paid' => true, 'price' => '24000.00', 'currency' => 'COP'];
    $link = ['payment_link_id' => 'pyl_1', 'kind' => 'balance', 'amount' => '56000.00', 'currency' => 'COP', 'provider' => 'manual', 'source' => 'booking'];

    expect($check('appointment.booked', $booked + ['total' => '80000.00', 'balance_due' => '56000.00']))->toBeNull()
        ->and($check('appointment.booked', $booked))->toBeNull('sin anticipo no van')
        ->and($check('appointment.booked', $booked + ['balance_due' => 56000]))->not->toBeNull()
        ->and($check('payment_link.paid', $link + ['payment_method' => 'cash']))->toBeNull()
        ->and($check('payment_link.expired', ['provider' => 'wompi'] + $link))->toBeNull()
        ->and($check('payment_link.paid', ['kind' => 'saldo'] + $link))->not->toBeNull();
});

it('v24: comprar un paquete de sesiones, usarlo, que esté por vencer, que se termine y que venza', function () {
    $registry = app(SchemaRegistry::class);
    $check = fn (string $event, array $props) => $registry->validateProperties($event, json_decode((string) json_encode($props)));
    expect(SchemaRegistry::VERSION)->toBeGreaterThanOrEqual(24);
    $package = ['purchase_id' => 'pku_1', 'package_id' => 'pkg_1', 'package_name' => '10 clases de yoga'];
    $all = [
        'purchased' => ['sessions' => 10, 'amount' => '450000.00', 'currency' => 'COP', 'source' => 'ai', 'manual' => false, 'expires_at' => null],
        'used' => ['appointment_id' => 'ap_1', 'sessions_left' => 0],
        'expiring' => ['days_left' => 30, 'sessions_left' => 4, 'expires_at' => '2027-03-22T04:59:59Z'],
        'finished' => ['sessions' => 10],
        'expired' => ['sessions_lost' => 3],
    ];
    foreach ($all as $name => $props) {
        expect($check("package.{$name}", $package + $props))->toBeNull($name)
            ->and($check("package.{$name}", $props))->not->toBeNull("{$name} sin su compra")
            ->and($check("package.{$name}", $package + $props + ['contact_name' => 'Ana']))->not->toBeNull("{$name} con un dato personal")
            ->and($registry->isKnownEvent("package.{$name}"))->toBeTrue($name)
            ->and($registry->isIngestible("package.{$name}"))->toBeFalse("{$name} solo lo genera el hub");
    }

    $booked = ['appointment_id' => 'ap_1', 'service_id' => 'bs_1', 'starts_at' => '2027-01-07T20:00:00Z', 'duration_min' => 60];
    expect($check('appointment.booked', $booked + ['package_id' => 'pkg_1', 'sessions_left' => 6]))->toBeNull()
        ->and($check('appointment.booked', $booked))->toBeNull('sin paquete no van')
        ->and($check('appointment.booked', $booked + ['sessions_left' => -1]))->not->toBeNull();
    $envelope = json_decode((string) file_get_contents(resource_path('schemas/events/_envelope.json')), true);
    expect(max($envelope['properties']['schema_version']['enum']))->toBe(SchemaRegistry::VERSION);
});

it('v26: mandar una cotización, que el cliente la abra, que la acepte o que diga que no', function () {
    $registry = app(SchemaRegistry::class);
    $check = fn (string $event, array $props) => $registry->validateProperties($event, json_decode((string) json_encode($props)));
    $quote = ['quote_id' => 'sqt_1', 'lead_id' => null, 'number' => 1042, 'version' => 2, 'value' => '3400000.00', 'currency' => 'COP'];
    $all = [
        'sent' => ['source' => 'document', 'lead_id' => null, 'quote_id' => 'sqt_1', 'service' => 'Pintar la casa', 'value' => '3400000.00', 'currency' => 'COP'],
        'viewed' => $quote + ['first' => true],
        'accepted' => $quote + ['deposit' => '1700000.00', 'by' => 'payment'],
        'declined' => $quote + ['reason' => 'price', 'by' => 'contact'],
    ];
    foreach ($all as $name => $props) {
        expect($check("quote.{$name}", $props))->toBeNull($name)
            ->and($check("quote.{$name}", array_diff_key($props, ['lead_id' => 1, 'currency' => 1])))->not->toBeNull("{$name} incompleto")
            ->and($check("quote.{$name}", $props + ['accepted_name' => 'Ana']))->not->toBeNull("{$name} con un dato personal")
            ->and($registry->isIngestible("quote.{$name}"))->toBeFalse("{$name} solo lo genera el hub");
    }
    expect(SchemaRegistry::VERSION)->toBeGreaterThanOrEqual(26);
});

it('v22: una suscripción que se pausó, que pidió cancelar o que se reactivó', function () {
    $registry = app(SchemaRegistry::class);
    foreach (['cancel_requested' => 'pending-cancel', 'paused' => 'on-hold', 'reactivated' => 'active'] as $kind => $status) {
        $props = (object) ['subscription_id' => '700', 'status' => $status, 'next_payment_at' => null, 'total' => '89000.00', 'currency' => 'COP',
            'billing_period' => 'month', 'customer_ref' => 'wc:77', 'parent_order_id' => '690'];
        expect($registry->isIngestible("subscription.{$kind}"))->toBeTrue($kind)->and($registry->validateProperties("subscription.{$kind}", $props))->toBeNull($kind);
        $props->motivo = 'muy cara';
        expect($registry->validateProperties("subscription.{$kind}", $props))->not->toBeNull($kind);
    }
    $example = json_decode((string) file_get_contents(resource_path('schemas/events/_envelope.example.json')), true);
    foreach ([19, 21, 22] as $version) {
        $example['schema_version'] = $version;
        expect($registry->validateEnvelope(json_decode((string) json_encode($example))))->toBeNull("el sobre v{$version} debe valer");
    }
});

it('v25: abrir un caso, que cambie y que se responda, sin nada de lo que contó la persona', function () {
    $registry = app(SchemaRegistry::class);
    $check = fn (string $event, array $props) => $registry->validateProperties($event, json_decode((string) json_encode($props)));
    expect(SchemaRegistry::VERSION)->toBeGreaterThanOrEqual(25);
    $case = ['case_id' => 'case_01MB0000000000000000000000', 'number' => 1042, 'kind' => 'claim'];
    $all = [
        'opened' => ['via' => 'form', 'order_id' => '1234', 'appointment_id' => null, 'due_at' => '2027-01-27T04:59:59Z'],
        'updated' => ['change' => 'extended', 'status' => 'reviewing', 'due_at' => '2027-02-11T04:59:59Z', 'rating' => null],
        'resolved' => ['on_time' => true, 'business_days' => 0, 'reopened' => 1],
    ];
    foreach ($all as $name => $props) {
        expect($check("case.{$name}", $case + $props))->toBeNull($name)
            ->and($check("case.{$name}", $props))->not->toBeNull("{$name} sin el caso")
            ->and($check("case.{$name}", ['kind' => 'otra'] + $case + $props))->not->toBeNull("{$name} de un tipo que no existe")
            ->and($check("case.{$name}", $case + $props + ['subject' => 'Llegó roto']))->not->toBeNull("{$name} con lo que contó")
            ->and($registry->isKnownEvent("case.{$name}"))->toBeTrue($name)
            ->and($registry->isIngestible("case.{$name}"))->toBeFalse("{$name} solo lo genera el hub");
    }
    expect($check('case.updated', ['change' => 'note'] + $case + $all['updated']))->not->toBeNull('una nota no es un cambio');
    $envelope = json_decode((string) file_get_contents(resource_path('schemas/events/_envelope.json')), true);
    expect(max($envelope['properties']['schema_version']['enum']))->toBe(SchemaRegistry::VERSION);
});
