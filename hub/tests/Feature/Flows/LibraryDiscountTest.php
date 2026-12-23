<?php

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\GraphValidator;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Library\LibraryCatalog;
use App\Domain\Flows\Library\LibraryDiscount;
use App\Domain\Flows\Models\Flow;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Support\TemplateNeeds;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * El descuento de una automatización lista (0.84.0, revisión M14): «Carrito abandonado» se activaba de un clic y le daba un
 * cupón del 10 % a cada persona sin decirlo. Antes de activarla se dice cuánto es, y el negocio lo cambia o lo quita.
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->fakeCoupons();
});

/** @return list<array<string, mixed>> los pasos de un tipo */
function discountNodes(array $graph, string ...$types): array
{
    return array_values(array_filter($graph['nodes'], fn (array $n) => in_array($n['type'], $types, true)));
}

it('la biblioteca dice el descuento que da cada una', function () {
    $library = collect($this->actingAs($this->owner)->getJson($this->api('/library'))->assertOk()->json('data'))->keyBy('key');

    expect($library['abandoned_cart']['discount'])->toBe(10)
        ->and($library['winback']['discount'])->toBe(15)
        ->and($library['post_purchase']['discount'])->toBeNull()
        ->and($library['nps']['discount'])->toBeNull();
});

it('antes de activarla dice cuánto, hasta cuándo y en qué mensajes, con el texto que de verdad sale', function () {
    $res = $this->actingAs($this->owner)->getJson($this->api('/library/winback'))->assertOk();
    $messages = collect($res->json('messages'))->keyBy('template_key');

    expect($res->json('trigger.segment_id'))->toStartWith('sg_') // con eso se dice «En riesgo», no «…»
        ->and($res->json('discount'))->toBe(['percent' => 15, 'expires_in_days' => 7, 'removable' => true])
        ->and($messages['wa_winback_coupon']['coupon'])->toBeTrue()
        ->and($messages['wa_winback_coupon']['text'])->toContain('15%')->not->toContain('10%')
        ->and($messages['winback_2']['coupon'])->toBeTrue()
        ->and($messages['winback_1']['coupon'])->toBeFalse();
});

it('se puede cambiar: los mensajes y la automatización quedan con ese descuento', function () {
    $preview = collect($this->actingAs($this->owner)->getJson($this->api('/library/abandoned_cart?discount=20'))->assertOk()->json('messages'))->keyBy('template_key');
    expect($preview['wa_abandoned_cart_coupon']['text'])->toContain('20%');

    $created = $this->actingAs($this->owner)->postJson($this->api('/library/abandoned_cart'), ['activate' => true, 'discount' => 20])->assertCreated();
    expect($created->json('activated'))->toBeTrue()
        ->and(discountNodes($created->json('graph'), 'coupon')[0]['config'])->toMatchArray(['kind' => 'percent', 'amount' => '20', 'expires_in_days' => 2]);
});

it('se puede quitar: sin cupón, sin los mensajes que lo anuncian y sin esperas que no llevan a nada', function () {
    $preview = $this->actingAs($this->owner)->getJson($this->api('/library/abandoned_cart?discount=0'))->assertOk();
    expect(array_column($preview->json('messages'), 'template_key'))->toBe(['wa_abandoned_cart_1', 'abandoned_cart_1'])
        // El de siempre: con eso se vuelve a poner.
        ->and($preview->json('discount.percent'))->toBe(10);

    $created = $this->actingAs($this->owner)->postJson($this->api('/library/abandoned_cart'), ['activate' => true, 'discount' => 0])->assertCreated();
    $graph = $created->json('graph');
    expect($created->json('activated'))->toBeTrue()
        ->and(discountNodes($graph, 'coupon'))->toBe([])
        ->and(count(discountNodes($graph, 'wait')))->toBe(2)
        ->and(array_column(array_column(discountNodes($graph, 'send_whatsapp', 'send_email'), 'config'), 'template_key'))->toBe(['wa_abandoned_cart_1', 'abandoned_cart_1']);
});

it('un regalo de cumpleaños no se puede quedar sin regalo: lo dice y no crea nada', function () {
    expect($this->actingAs($this->owner)->getJson($this->api('/library/birthday'))->json('discount.removable'))->toBeFalse();

    $this->actingAs($this->owner)->postJson($this->api('/library/birthday'), ['activate' => true, 'discount' => 0])
        ->assertUnprocessable()->assertJsonPath('errors.discount.0', 'Sin el descuento no queda ningún mensaje por enviar. Cambia el porcentaje o crea una desde cero.');
    $this->actingAs($this->owner)->postJson($this->api('/library/birthday'), ['activate' => true, 'discount' => 140])->assertUnprocessable();
    expect(Flow::query()->where('template_key', 'birthday')->exists())->toBeFalse();
});

it('dice si Meta tiene que revisar los textos antes de que empiece', function () {
    $waits = fn (): bool => $this->actingAs($this->owner)->getJson($this->api('/library/abandoned_cart'))->assertOk()->json('needs_approval');
    expect($waits())->toBeFalse();

    // Con el número oficial y los textos sin aprobar, quedan en revisión; con un WhatsApp no oficial salen de una vez.
    DB::table('templates')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->delete();
    expect($waits())->toBeTrue();
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->update(['provider' => 'zender']);
    expect($waits())->toBeFalse();
});

it('dice si falta la tienda que crea los cupones', function () {
    $available = fn (string $key): bool => $this->actingAs($this->owner)->getJson($this->api("/library/{$key}"))->assertOk()->json('coupons_available');
    expect($available('abandoned_cart'))->toBeTrue()->and($available('post_purchase'))->toBeTrue();

    DB::table('sites')->where('workspace_id', $this->ws->id)->update(['status' => 'disconnected']);
    expect($available('abandoned_cart'))->toBeFalse()->and($available('post_purchase'))->toBeTrue();
});

it('quitar el descuento deja un recorrido válido en todas, con cualquier canal conectado', function () {
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $seen = 0;
        foreach (FlowLibrary::all() as $flow) {
            foreach ([[true, true], [true, false], [false, true]] as [$whatsapp, $email]) {
                $adapted = LibraryAdapter::forWorkspace($flow, $this->ws->id, $whatsapp, $email, true, false);
                $discount = is_array($adapted['graph']) ? LibraryDiscount::of($adapted['graph']) : null;
                if ($discount === null || ! $discount['removable']) {
                    continue;
                }
                $seen++;
                $graph = LibraryDiscount::apply($adapted['graph'], 0);
                $issues = app(GraphValidator::class)->validate(Graph::fromArray($graph), $this->ws->id, $flow['trigger']);
                expect($issues)->toBe([], $flow['key'])
                    ->and(LibraryCatalog::messages($graph))->toBeGreaterThan(0)
                    ->and(LibraryDiscount::of($graph))->toBeNull();
            }
        }
        expect($seen)->toBeGreaterThan(3);
    });
});

it('sabe qué textos anuncian el cupón igual que la revisión de las plantillas', function () {
    foreach (TemplateLibrary::keys() as $key) {
        $entry = (array) TemplateLibrary::entry($key);
        $about = $entry['channel'] === 'email'
            ? TemplateNeeds::ofParts(array_values(array_filter(TemplateLibrary::attributes($key), 'is_string')))['about']
            : TemplateNeeds::ofParts([(string) json_encode($entry['copy'], JSON_UNESCAPED_UNICODE)])['about'];
        expect(LibraryDiscount::shown($key))->toBe(in_array('cupon', $about, true), $key);
    }
});

it('lo que promete cada una es cierto con cualquier canal conectado', function () {
    foreach (FlowLibrary::all() as $flow) {
        $steps = fn (bool $whatsapp, bool $email): int => count((array) (LibraryAdapter::forWorkspace($flow, $this->ws->id, $whatsapp, $email, true, false)['graph']['nodes'] ?? []));
        if (min($steps(true, false), $steps(false, true)) < $steps(true, true)) {
            // Con un solo canal hay pasos que no se crean: la descripción no puede decir «correo a las 4 horas».
            expect($flow['description'])->not->toMatch('/(WhatsApp|correo) (a|al|a los|a las) /iu');
        }
    }
});
