<?php

use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Sites\Models\Site;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * El descuento de una estrategia (0.84.0): se dice cuánto es antes de prenderla, se puede cambiar o quitar, y un negocio sin tienda no
 * promete un cupón que nadie puede crear.
 */

beforeEach(function () {
    $this->strategyWorld();
    FakeAiGateway::install();
});

/** @return array<string, mixed> el recorrido que corre o que va a correr */
function strategyDiscountGraph($test, string $key): array
{
    $flow = $test->inWs(fn () => Flow::query()->where('template_key', $key)->firstOrFail());

    return (array) $test->inWs(fn () => FlowVersion::query()->where('flow_id', $flow->id)->orderByDesc('version')->value('graph'));
}

/** @return list<string> */
function strategyDiscountTypes(array $graph): array
{
    return array_values(collect((array) ($graph['nodes'] ?? []))->pluck('type')->all());
}

/** @return array<string, mixed> el paso «Cupón» de la automatización */
function strategyDiscountCoupon($test, string $key): array
{
    return (array) (collect((array) strategyDiscountGraph($test, $key)['nodes'])->firstWhere('type', 'coupon')['config'] ?? []);
}

/** @return array<string, mixed> la estrategia como la ve la hoja, con otro descuento si se dice */
function strategyDiscountDetail($test, string $key, string $query = ''): array
{
    return (array) $test->actingAs($test->owner)->getJson($test->strategies('/'.$key.$query))->assertOk()->json();
}

/** @return OnsiteWidget la ventana de bienvenida que quedó */
function strategyDiscountPopup($test): OnsiteWidget
{
    return $test->inWs(fn () => OnsiteWidget::query()->where('kind', 'popup')->firstOrFail());
}

it('cada estrategia dice el cupón que da antes de prenderla, y las demás no hablan de uno', function () {
    $winback = strategyDiscountDetail($this, 'winback');
    expect($winback['discount'])->toBe(['percent' => 15, 'label' => 'un cupón del 15 %', 'expires_in_days' => 7, 'removable' => true, 'editable' => true, 'to' => null])
        ->and(strategyDiscountDetail($this, 'abandoned_cart')['discount'])->toMatchArray(['percent' => 10, 'expires_in_days' => 2, 'removable' => true])
        // Sin el cupón no queda ningún mensaje por enviar.
        ->and(strategyDiscountDetail($this, 'birthday')['discount'])->toMatchArray(['percent' => 10, 'removable' => false])
        ->and(strategyDiscountDetail($this, 'welcome_popup')['discount'])->toMatchArray(['percent' => 10, 'expires_in_days' => 7, 'removable' => true, 'editable' => true])
        ->and(strategyDiscountDetail($this, 'review_request')['discount'])->toBeNull()
        ->and(strategyDiscountDetail($this, 'whatsapp_button')['discount'])->toBeNull();

    // La vista previa muestra el 15 % que de verdad da, no el 10 % del ejemplo, y qué mensaje lleva el cupón.
    $messages = collect($winback['preview']['messages'])->keyBy('template');
    expect($messages['winback_2']['coupon'])->toBe('15%')->and($messages['winback_1']['coupon'])->toBeNull();
});

it('con otro porcentaje, la vista previa y los pasos cambian; sin el cupón, dejan de nombrarlo', function () {
    expect(collect(strategyDiscountDetail($this, 'winback', '?discount=25')['preview']['messages'])->pluck('coupon', 'template')->all())->toBe(['winback_1' => null, 'winback_2' => '25%']);

    $without = strategyDiscountDetail($this, 'winback', '?discount=0');
    expect(collect($without['preview']['messages'])->pluck('template')->all())->toBe(['winback_1'])
        ->and(implode(' ', [...$without['steps'], $without['promise']]))->not->toContain('cupón')->not->toContain('oferta')
        // Sigue diciendo el recomendado: es el valor con el que abre la hoja.
        ->and($without['discount']['percent'])->toBe(15);

    $cart = strategyDiscountDetail($this, 'abandoned_cart', '?discount=0');
    expect(implode(' ', $cart['steps']))->not->toContain('cupón')
        ->and(implode(' ', strategyDiscountDetail($this, 'abandoned_cart')['steps']))->toContain('cupón');

    $popup = strategyDiscountDetail($this, 'welcome_popup', '?discount=0');
    expect($popup['preview']['title'])->toBe('Entérate antes que nadie')
        ->and(implode(' ', [...$popup['steps'], $popup['promise']]))->not->toContain('cupón')->not->toContain('descuento');

    // En una que no se puede quitar, lo dice en lugar de crear una automatización vacía.
    $this->actingAs($this->owner)->getJson($this->strategies('/birthday?discount=0'))->assertUnprocessable()->assertJsonValidationErrors('discount');
    $this->actingAs($this->owner)->getJson($this->strategies('/winback?discount=140'))->assertUnprocessable()->assertJsonValidationErrors('discount');
});

it('prenderla con otro descuento deja la automatización con ese; sin descuento, sin el cupón', function () {
    $this->actingAs($this->owner)->postJson($this->strategies('/winback/activate'), ['discount' => 20])->assertOk();
    expect(strategyDiscountCoupon($this, 'winback')['amount'])->toBe('20');

    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'), ['discount' => 0])->assertOk();
    expect(strategyDiscountTypes(strategyDiscountGraph($this, 'abandoned_cart')))->not->toContain('coupon')->toContain('send_email');

    // Ya existe: se dice el que tiene y dónde cambiarlo.
    $detail = strategyDiscountDetail($this, 'winback');
    expect($detail['discount'])->toMatchArray(['percent' => 20, 'label' => 'un cupón del 20 %', 'editable' => false, 'removable' => false])
        ->and($detail['discount']['to'])->toStartWith('flujos/fl_')
        ->and(collect($detail['preview']['messages'])->pluck('coupon')->all())->toBe([null, '20%'])
        ->and(strategyDiscountDetail($this, 'abandoned_cart')['discount'])->toBeNull();

    $this->actingAs($this->owner)->postJson($this->strategies('/birthday/activate'), ['discount' => 0])->assertUnprocessable();
    expect($this->inWs(fn () => Flow::query()->where('template_key', 'birthday')->count()))->toBe(0);
});

it('la bienvenida da el mismo cupón que la ventana', function () {
    $this->actingAs($this->owner)->postJson($this->strategies('/welcome_popup/activate'), ['discount' => 20])->assertOk();
    $widget = strategyDiscountPopup($this);
    expect($widget->coupon_config['amount'])->toBe('20')->and($widget->content['title'])->toBe('20% en tu primera compra')
        ->and(strategyDiscountCoupon($this, 'welcome'))->toMatchArray(['kind' => 'percent', 'amount' => '20', 'expires_in_days' => 7]);

    $detail = strategyDiscountDetail($this, 'welcome_popup');
    expect($detail['discount'])->toMatchArray(['percent' => 20, 'editable' => false, 'to' => 'en-el-sitio?widget='.$widget->publicId()])
        ->and($detail['preview']['title'])->toBe('20% en tu primera compra');
});

it('sin descuento, la ventana invita a recibir novedades y la bienvenida sale sin cupón', function () {
    $this->actingAs($this->owner)->postJson($this->strategies('/welcome_popup/activate'), ['discount' => 0])->assertOk();
    $widget = strategyDiscountPopup($this);
    expect($widget->coupon_config['enabled'])->toBeFalse()->and($widget->name)->toBe('Ventana de bienvenida')
        // Lo que se ve (el botón de recibir el cupón por WhatsApp solo aparece si hay uno).
        ->and(array_intersect_key($widget->content, array_flip(['title', 'body', 'cta', 'success'])))->toBe([
            'title' => 'Entérate antes que nadie', 'body' => 'Déjanos tu correo y recibe nuestras novedades y ofertas.', 'cta' => 'Quiero recibirlas', 'success' => '¡Gracias! Te escribimos muy pronto.',
        ])
        ->and(strategyDiscountTypes(strategyDiscountGraph($this, 'welcome')))->not->toContain('coupon')->toContain('send_email');
});

it('un negocio sin tienda no manda la bienvenida con cupón: el popup invita a escribir y nada más', function () {
    $this->inWs(fn () => Site::query()->whereKey($this->site->id)->update(['platform' => 'wordpress']));
    $detail = strategyDiscountDetail($this, 'welcome_popup');
    expect($detail['discount'])->toBeNull()
        // La promesa, los pasos y la vista previa dicen lo que va a pasar: nadie recibe un regalo ni un cupón.
        ->and(implode(' ', [$detail['promise'], ...$detail['steps'], $detail['preview']['title'], $detail['preview']['body']]))->not->toContain('regalo')->not->toContain('cupón')
        // Tampoco se nombra la bienvenida entre lo que se va a crear.
        ->and(collect($detail['parts'])->pluck('kind')->all())->not->toContain('flow');

    $this->actingAs($this->owner)->postJson($this->strategies('/welcome_popup/activate'))->assertOk();
    expect(strategyDiscountPopup($this)->coupon_config['enabled'])->toBeFalse()
        ->and($this->inWs(fn () => Flow::query()->where('template_key', 'welcome')->count()))->toBe(0);
});

it('una tienda que todavía no se conecta ve la ventana como va a quedar: con su cupón', function () {
    $this->inWs(fn () => Site::query()->whereKey($this->site->id)->update(['status' => 'pending']));
    $detail = strategyDiscountDetail($this, 'welcome_popup');
    expect($detail['discount'])->toMatchArray(['percent' => 10, 'editable' => true])
        ->and($detail['preview']['title'])->toBe('10% en tu primera compra')->and($detail['promise'])->toContain('regalo');
});

it('el asistente dice el descuento de cada una y la prende con el que se eligió', function () {
    $this->ws->forceFill(['settings' => array_replace_recursive((array) $this->ws->settings, ['onboarding' => ['business_type' => 'store']])])->save();
    $state = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/onboarding")->assertOk()->json();
    $cart = collect($state['recommended'])->firstWhere('key', 'abandoned_cart');
    expect($cart['discount'])->toMatchArray(['percent' => 10, 'editable' => true]);

    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/onboarding/strategies", ['keys' => ['abandoned_cart'], 'discounts' => ['abandoned_cart' => 5]])->assertOk();
    expect(strategyDiscountCoupon($this, 'abandoned_cart')['amount'])->toBe('5');

    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/onboarding/strategies", ['keys' => ['abandoned_cart'], 'discounts' => ['abandoned_cart' => 101]])->assertUnprocessable();
});

it('el botón de una recomendación dice el descuento que daría y usa el que se elija', function () {
    $insight = fn (array $action) => $this->inWs(fn () => Insight::query()->create([
        'detector_key' => 'essential_flow_inactive', 'severity' => 'opportunity', 'title' => 'Prueba', 'facts' => [], 'recommended_action' => $action,
        'status' => 'new', 'fingerprint' => 'x:'.Str::random(6), 'valid_until' => now()->addDays(7),
    ]));
    $api = "/api/w/{$this->ws->publicId()}/insights";
    $flow = $insight(['label' => 'Activa', 'to' => 'flujos', 'kind' => 'activate_flow', 'payload' => ['library_key' => 'abandoned_cart']]);
    $strategy = $insight(['label' => 'Prende', 'to' => 'estrategias/winback', 'kind' => 'activate_strategy', 'payload' => ['strategy_key' => 'winback']]);
    $link = $insight(['label' => 'Revisa', 'to' => 'resultados']);

    $list = collect($this->actingAs($this->owner)->getJson($api)->assertOk()->json('data'))->keyBy('id');
    expect($list[$flow->publicId()]['action']['discount'])->toMatchArray(['percent' => 10, 'editable' => true, 'name' => FlowLibrary::find('abandoned_cart')['name']])
        ->and($list[$strategy->publicId()]['action']['discount'])->toMatchArray(['percent' => 15, 'label' => 'un cupón del 15 %', 'name' => __('strategies.items.winback.name')])
        ->and($list[$link->publicId()]['action'])->not->toHaveKey('discount');

    $this->actingAs($this->owner)->postJson("{$api}/{$flow->publicId()}/act", ['discount' => 12])->assertOk()->assertJsonPath('result', 'flow_activated');
    expect(strategyDiscountCoupon($this, 'abandoned_cart')['amount'])->toBe('12');
    $this->actingAs($this->owner)->postJson("{$api}/{$strategy->publicId()}/act", ['discount' => 0])->assertOk()->assertJsonPath('result', 'strategy_activated');
    expect(strategyDiscountTypes(strategyDiscountGraph($this, 'winback')))->not->toContain('coupon');
});

it('una recomendación sin mensajes que queden sin el cupón lo dice y no prende nada', function () {
    $insight = $this->inWs(fn () => Insight::query()->create([
        'detector_key' => 'essential_flow_inactive', 'severity' => 'opportunity', 'title' => 'Prueba', 'facts' => [], 'status' => 'new',
        'recommended_action' => ['label' => 'Prende', 'to' => 'estrategias/birthday', 'kind' => 'activate_strategy', 'payload' => ['strategy_key' => 'birthday']],
        'fingerprint' => 'x:'.Str::random(6), 'valid_until' => now()->addDays(7),
    ]));
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/insights/{$insight->publicId()}/act", ['discount' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('discount');
    expect($insight->refresh()->status)->toBe('new')->and($this->inWs(fn () => Flow::query()->count()))->toBe(0);
});

it('toda estrategia que da un cupón tiene su versión sin él, si se le puede quitar', function () {
    foreach (StrategyRegistry::all() as $definition) {
        $detail = strategyDiscountDetail($this, $definition->key);
        if (($detail['discount']['removable'] ?? false) !== true) {
            continue;
        }
        $without = strategyDiscountDetail($this, $definition->key, '?discount=0');
        $said = mb_strtolower(implode(' ', [$without['promise'], ...$without['steps'], json_encode($without['preview'], JSON_UNESCAPED_UNICODE)]));
        expect($said)->not->toContain('cupón', $definition->key)->not->toContain('descuento', $definition->key);
    }
    expect(app(StrategyCatalog::class)->detail($this->ws->refresh(), 'no_existe'))->toBeNull();
});

it('con WhatsApp y sin correo dice cuántos mensajes suma conectarlo, solo antes de prenderla', function () {
    $this->strategyWorld(channels: ['whatsapp']);
    foreach (['wa_winback_coupon', 'wa_abandoned_cart_1', 'wa_abandoned_cart_coupon', 'wa_birthday'] as $approved) {
        $this->waTemplate($approved);
    }

    // Recuperación: el mensaje personal solo sale por correo; el del cupón va por WhatsApp (el correo es su alternativa).
    expect(strategyDiscountDetail($this, 'winback')['preview'])->toMatchArray(['kind' => 'messages', 'email_only' => 1])
        ->and(collect(strategyDiscountDetail($this, 'winback')['preview']['messages'])->pluck('template')->all())->toBe(['wa_winback_coupon'])
        ->and(strategyDiscountDetail($this, 'abandoned_cart')['preview']['email_only'])->toBe(1)
        ->and(strategyDiscountDetail($this, 'abandoned_cart', '?discount=0')['preview']['email_only'])->toBe(1)
        // Cumpleaños: el correo es solo la alternativa del WhatsApp.
        ->and(strategyDiscountDetail($this, 'birthday')['preview']['email_only'])->toBe(0);

    $this->actingAs($this->owner)->postJson($this->strategies('/winback/activate'))->assertOk();
    expect(strategyDiscountDetail($this, 'winback')['preview']['email_only'])->toBe(0);

    $this->channel('email');
    expect(strategyDiscountDetail($this, 'abandoned_cart')['preview']['email_only'])->toBe(0);
});
