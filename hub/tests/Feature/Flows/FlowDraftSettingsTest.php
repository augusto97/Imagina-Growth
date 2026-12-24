<?php

use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\EnrollContacts;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Lo que se guarda en una automatización no vale hasta publicarla, dos pestañas no se pisan, y activar no manda de golpe lo
 * viejo ni a todos los que ya cumplen (0.78.0).
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->fakeCoupons();
    $this->fake = FakeMessageDispatcher::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->patch = fn (string $id, array $data) => $this->actingAs($this->owner)->patchJson($this->api("/{$id}"), $data);
    $this->act = fn (string $id, string $action, array $data = []) => $this->actingAs($this->owner)->postJson($this->api("/{$id}/{$action}"), $data);
    $this->wa = fn (string $template = 'wa_birthday') => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'wa', 'type' => 'send_whatsapp', 'config' => ['template_key' => $template]]], 'edges' => [['from' => 'trigger', 'to' => 'wa']]];
    /** Una automatización publicada y activa. */
    $this->live = function (array $trigger, array $graph, array $settings = []): string {
        $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Prueba'])->assertCreated()->json('id');
        ($this->patch)($id, ['trigger' => $trigger, 'graph' => $graph] + $settings)->assertOk();
        ($this->act)($id, 'publish')->assertOk();
        ($this->act)($id, 'activate')->assertOk();

        return $id;
    };
    $this->runs = fn () => ($this->in)(fn () => FlowRun::query()->orderBy('id')->get());
});

it('en una activa, el disparador, la meta y las exclusiones esperan en el borrador hasta publicar', function () {
    $id = ($this->live)(['type' => 'event', 'event' => 'order.created', 'filters' => []], ($this->wa)(), ['goal' => ['event' => 'order.paid']]);
    $other = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Otra'])->json('id');

    $saved = ($this->patch)($id, ['trigger' => ['type' => 'event', 'event' => 'cart.abandoned', 'filters' => []], 'goal' => ['event' => 'checkout.started'], 'exclusions' => [$other],
        'reentry_policy' => ['mode' => 'always'], 'graph' => ($this->wa)('wa_replenishment'), 'holdout_pct' => 10, 'name' => 'Carritos'])->assertOk();
    // La pantalla edita el borrador; lo publicado sigue igual.
    expect($saved->json('trigger.event'))->toBe('cart.abandoned')->and($saved->json('goal.event'))->toBe('checkout.started')->and($saved->json('exclusions'))->toBe([$other])
        ->and($saved->json('pending'))->toEqualCanonicalizing(['trigger', 'goal', 'exclusions', 'reentry_policy'])->and($saved->json('has_draft'))->toBeTrue();
    $flow = ($this->in)(fn () => Flow::findByPublicId($id));
    expect($flow->trigger['event'])->toBe('order.created')->and($flow->goal['event'])->toBe('order.paid')->and($flow->exclusions ?? [])->toBe([])
        ->and($flow->name)->toBe('Carritos')->and($flow->holdout_pct)->toBe(10);
    expect($this->actingAs($this->owner)->getJson($this->api("/{$id}"))->json('trigger.event'))->toBe('cart.abandoned');
    ($this->in)(fn () => $flow->forceFill(['holdout_pct' => 0])->save());

    $this->flowEvent('cart.abandoned', $this->cartProps());
    expect(($this->runs)())->toHaveCount(0);
    ($this->act)($id, 'publish')->assertOk()->assertJsonPath('pending', [])->assertJsonPath('trigger.event', 'cart.abandoned');
    $this->flowEvent('cart.abandoned', $this->cartProps());
    expect(($this->runs)())->toHaveCount(1);
    $flow = ($this->in)(fn () => Flow::findByPublicId($id));
    expect($flow->goal['event'])->toBe('checkout.started')->and($flow->exclusions)->toHaveCount(1)->and($flow->reentry_policy)->toBe(['mode' => 'always']);

    // Restaurar la primera versión trae también su disparador, otra vez como borrador.
    $first = collect($saved->json('versions'))->last()['id'];
    ($this->act)($id, "restore/{$first}")->assertOk()->assertJsonPath('trigger.event', 'order.created')->assertJsonPath('goal.event', 'order.paid');
    expect(($this->in)(fn () => Flow::findByPublicId($id))->trigger['event'])->toBe('cart.abandoned');
});

it('volver a lo publicado deja de ser un cambio pendiente, y sin publicar los ajustes valen al guardar', function () {
    $trigger = ['type' => 'event', 'event' => 'order.created', 'filters' => []];
    $id = ($this->live)($trigger, ($this->wa)());
    ($this->patch)($id, ['trigger' => ['type' => 'manual']])->assertOk()->assertJsonPath('pending', ['trigger']);
    ($this->patch)($id, ['trigger' => $trigger])->assertOk()->assertJsonPath('pending', []);

    $draft = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Nueva'])->json('id');
    ($this->patch)($draft, ['trigger' => $trigger])->assertOk()->assertJsonPath('pending', []);
    expect(($this->in)(fn () => Flow::findByPublicId($draft))->trigger['event'])->toBe('order.created');
});

it('dos pestañas: la segunda no guarda encima de lo que guardó la primera sin saberlo', function () {
    $id = ($this->live)(['type' => 'event', 'event' => 'order.created', 'filters' => []], ($this->wa)());
    $opened = $this->actingAs($this->owner)->getJson($this->api("/{$id}"))->json('revision');
    $first = ($this->patch)($id, ['name' => 'Desde la primera', 'base_revision' => $opened])->assertOk();
    expect($first->json('revision'))->not->toBe($opened);

    ($this->patch)($id, ['name' => 'Desde la segunda', 'base_revision' => $opened])->assertUnprocessable()->assertJsonValidationErrors('revision');
    ($this->act)($id, 'publish', ['base_revision' => $opened])->assertUnprocessable()->assertJsonValidationErrors('revision');
    expect(($this->in)(fn () => Flow::findByPublicId($id))->name)->toBe('Desde la primera');
    // Con la huella nueva, o a propósito (sin huella), guarda.
    ($this->patch)($id, ['name' => 'Al día', 'base_revision' => $first->json('revision')])->assertOk();
    ($this->patch)($id, ['name' => 'Lo mío'])->assertOk()->assertJsonPath('name', 'Lo mío');
});

it('no se publica con un correo sin asunto o en blanco', function () {
    $graph = ($this->wa)();
    $graph['nodes'][1] = ['id' => 'wa', 'type' => 'send_email', 'config' => ['template_key' => 'birthday']];
    $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Cumple'])->json('id');
    $key = DB::table('templates')->where('workspace_id', $this->ws->id)->where('channel', 'email')->orderBy('id')->first();
    $graph['nodes'][1]['config'] = ['template_id' => 'tpl_'.$key->id];
    ($this->patch)($id, ['trigger' => ['type' => 'manual'], 'graph' => $graph])->assertOk()->assertJsonPath('issues', []);
    DB::table('templates')->where('id', $key->id)->update(['subject' => null]);
    expect(($this->act)($id, 'publish')->assertUnprocessable()->json('errors')['graph.nodes.wa'][0])->toContain('asunto');
});

it('al reactivar dice cuántas personas quedaron a medias, y se puede terminar con ellas; la compra en pausa se escucha', function () {
    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w', 'type' => 'wait', 'config' => ['duration' => ['value' => 1, 'unit' => 'hours']]], ['id' => 'wa', 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_birthday']]],
        'edges' => [['from' => 'trigger', 'to' => 'w'], ['from' => 'w', 'to' => 'wa']]];
    $id = ($this->live)(['type' => 'manual'], $graph, ['goal' => ['event' => 'order.paid']]);
    $people = [$this->contact, $this->flowContact('luis@ejemplo.com', '+573009998877'), $this->flowContact('eva@ejemplo.com', '+573009998866')];
    ($this->in)(fn () => app(EnrollContacts::class)->handle(Flow::findByPublicId($id), array_column($people, 'id')));
    expect($this->actingAs($this->owner)->getJson($this->api("/{$id}/entry"))->json())->toBe(['waiting' => null, 'threshold' => null, 'watch' => null]);
    ($this->act)($id, 'pause')->assertOk();

    // Un mes después, en pausa, una de ellas compra: no se le escribe al volver.
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', 'America/Bogota'));
    $this->flowEvent('order.paid', ['order' => ['order_id' => '9']], $people[2]);
    expect(($this->runs)()->where('exit_reason', 'goal_reached')->pluck('contact_id')->all())->toBe([$people[2]->id]);
    $entry = $this->actingAs($this->owner)->getJson($this->api("/{$id}/entry"))->assertOk()->json('waiting');
    expect($entry['people'])->toBe(2)->and(CarbonImmutable::parse($entry['since'])->setTimezone('America/Bogota')->toDateTimeString())->toBe('2026-11-18 11:00:00');

    ($this->act)($id, 'activate', ['waiting' => 'finish'])->assertOk()->assertJsonPath('status', 'active');
    $this->artisan('igr:flows:tick')->assertSuccessful();
    expect($this->fake->dispatched)->toBe([])->and(($this->runs)()->where('exit_reason', 'flow_paused'))->toHaveCount(2);
});

it('al reactivar y seguir con ellas, se les escribe como antes', function () {
    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w', 'type' => 'wait', 'config' => ['duration' => ['value' => 1, 'unit' => 'hours']]], ['id' => 'wa', 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_birthday']]],
        'edges' => [['from' => 'trigger', 'to' => 'w'], ['from' => 'w', 'to' => 'wa']]];
    $id = ($this->live)(['type' => 'manual'], $graph);
    ($this->in)(fn () => app(EnrollContacts::class)->handle(Flow::findByPublicId($id), [$this->contact->id]));
    ($this->act)($id, 'pause')->assertOk();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 12:00:00', 'America/Bogota'));
    ($this->act)($id, 'activate')->assertOk();
    $this->artisan('igr:flows:tick')->assertSuccessful();
    expect($this->fake->dispatched)->toHaveCount(1);
});

it('una estrategia que se vuelve a prender no manda lo que debía salir hace días, y sí lo reciente', function () {
    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w', 'type' => 'wait', 'config' => ['duration' => ['value' => 1, 'unit' => 'hours']]], ['id' => 'wa', 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_birthday']]],
        'edges' => [['from' => 'trigger', 'to' => 'w'], ['from' => 'w', 'to' => 'wa']]];
    $id = ($this->live)(['type' => 'manual'], $graph);
    $enroll = fn ($contact) => ($this->in)(fn () => app(EnrollContacts::class)->handle(Flow::findByPublicId($id), [$contact->id]));
    $enroll($this->contact);
    $this->travelTo(CarbonImmutable::parse('2026-11-24 10:00:00', 'America/Bogota'));
    $recent = $this->flowContact('luis@ejemplo.com', '+573009998877');
    $enroll($recent);
    // El de hace seis días seguía esperando: el motor estuvo quieto con la pausa.
    ($this->act)($id, 'pause')->assertOk();
    $this->travel(2)->hours();
    ($this->in)(fn () => app(ChangeFlowStatus::class)->handle(Flow::findByPublicId($id), Flow::ACTIVE, ChangeFlowStatus::STALE));
    $this->artisan('igr:flows:tick')->assertSuccessful();
    expect(array_map(fn ($m) => $m->contactId, $this->fake->dispatched))->toBe([$recent->id])
        ->and(($this->runs)()->where('exit_reason', 'flow_paused')->pluck('contact_id')->all())->toBe([$this->contact->id]);
});

it('por umbral: dice cuántos entrarían y lo que costaría; «solo desde ahora» deja por fuera a los que ya lo cumplen', function () {
    DB::table('wa_rates')->insert(['country' => 'CO', 'category' => 'marketing', 'rate_usd' => 0.0125, 'effective_from' => '2026-01-01']);
    $people = [$this->contact, $this->flowContact('luis@ejemplo.com', '+573009998877'), $this->flowContact('eva@ejemplo.com', '+573009998866', ['email'])];
    $set = fn ($contact, int $orders) => DB::table('contacts')->where('id', $contact->id)->update(['orders_count' => $orders]);
    array_map(fn ($c) => $set($c, 3), $people);
    $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Frecuentes'])->json('id');
    ($this->patch)($id, ['trigger' => ['type' => 'threshold', 'metric' => 'orders_count', 'operator' => 'gte', 'value' => 3], 'graph' => ($this->wa)()])->assertOk();
    ($this->act)($id, 'publish')->assertOk();
    $entry = $this->actingAs($this->owner)->getJson($this->api("/{$id}/entry"))->assertOk()->json('threshold');
    expect($entry)->toMatchArray(['people' => 3, 'whatsapp' => 2])->and($entry['whatsapp_cost']['usd'])->toBe(0.025)->and($entry['whatsapp_cost']['currency'])->toBe('COP');

    ($this->act)($id, 'activate', ['only_new' => true])->assertOk();
    $enter = fn () => $this->artisan('igr:flows:date-triggers')->assertSuccessful();
    $enter();
    expect(($this->runs)())->toHaveCount(0)->and(DB::table('flow_threshold_skips')->count())->toBe(3);
    // Quien lo cumple desde ahora sí entra; y quien dejó de cumplirlo y lo vuelve a cumplir, también.
    $new = $this->flowContact('sol@ejemplo.com', '+573009998855');
    $set($new, 4);
    $set($people[1], 0);
    $enter();
    expect(($this->runs)()->pluck('contact_id')->all())->toBe([$new->id]);
    $set($people[1], 5);
    $enter();
    expect(($this->runs)()->pluck('contact_id')->all())->toBe([$new->id, $people[1]->id]);

    // Un umbral más bajo en la activa no cambia nada hasta publicar, y ahí también se puede dejar por fuera a los de hoy.
    ($this->patch)($id, ['trigger' => ['type' => 'threshold', 'metric' => 'orders_count', 'operator' => 'gte', 'value' => 1]])->assertOk();
    $low = $this->flowContact('leo@ejemplo.com', '+573009998844');
    $enter();
    expect(($this->runs)())->toHaveCount(2)->and($this->actingAs($this->owner)->getJson($this->api("/{$id}/entry"))->json('threshold.people'))->toBe(1);
    ($this->act)($id, 'publish', ['only_new' => true])->assertOk();
    $enter();
    expect(($this->runs)()->pluck('contact_id'))->not->toContain($low->id);
});

it('sin elegir nada, activar por umbral mete a todos, como antes', function () {
    DB::table('contacts')->where('id', $this->contact->id)->update(['orders_count' => 3]);
    ($this->live)(['type' => 'threshold', 'metric' => 'orders_count', 'operator' => 'gte', 'value' => 3], ($this->wa)());
    $this->artisan('igr:flows:date-triggers')->assertSuccessful();
    expect(($this->runs)())->toHaveCount(1);
});

it('si la tienda no crea el cupón, el paso lo intenta a los 5, 15 y 60 minutos antes de seguir', function () {
    $store = new class implements CouponIssuer
    {
        public int $calls = 0;

        public int $failures = 2;

        public function issue(CouponSpec $spec): CouponIssued
        {
            if (++$this->calls <= $this->failures) {
                throw new CouponIssueException('El sitio no pudo crear el cupón: tardó demasiado');
            }

            return CouponIssued::query()->forceCreate(['site_id' => DB::table('sites')->value('id'), 'workspace_id' => DB::table('sites')->value('workspace_id'), 'code' => 'HOLA-'.$this->calls, 'contact_id' => $spec->contactId,
                'source_type' => $spec->sourceType, 'source_id' => $spec->sourceId, 'kind' => $spec->kind, 'amount' => $spec->amount, 'status' => 'active']);
        }
    };
    app()->instance(CouponIssuer::class, $store);
    $graph = ($this->wa)();
    $graph['nodes'][] = ['id' => 'c', 'type' => 'coupon', 'config' => ['kind' => 'percent', 'amount' => '10', 'expires_in_days' => 3]];
    $graph['edges'] = [['from' => 'trigger', 'to' => 'c'], ['from' => 'c', 'to' => 'wa']];
    $id = ($this->live)(['type' => 'manual'], $graph);
    $tick = function (int $minutes) {
        $this->travel($minutes)->minutes();
        $this->artisan('igr:flows:tick')->assertSuccessful();
    };
    $enroll = fn ($contact) => ($this->in)(fn () => app(EnrollContacts::class)->handle(Flow::findByPublicId($id), [$contact->id]));
    $enroll($this->contact);
    expect($store->calls)->toBe(1)->and($this->fake->dispatched)->toBe([]);
    $tick(4);
    expect($store->calls)->toBe(1);
    $tick(2);
    expect($store->calls)->toBe(2)->and($this->fake->dispatched)->toBe([]);
    $tick(16);
    expect($store->calls)->toBe(3)->and($this->fake->dispatched)->toHaveCount(1)->and($this->fake->dispatched[0]->context['cupon']['codigo'])->toBe('HOLA-3');

    // Si no lo crea ninguna de las cuatro veces, sigue y los resultados del paso lo dicen.
    $store->failures = 99;
    $enroll($this->flowContact('luis@ejemplo.com', '+573009998877'));
    foreach ([6, 16, 61] as $minutes) {
        $tick($minutes);
    }
    expect($store->calls)->toBe(7)->and(($this->in)(fn () => FlowRunStep::query()->where('node_id', 'c')->pluck('outcome')->all()))->toBe(['continue', 'failed']);
    expect($this->actingAs($this->owner)->getJson($this->api("/{$id}/analytics"))->json('nodes.c.outcomes'))->toEqual(['continue' => 1, 'failed' => 1]);
});

it('«Confirmar contraentrega» reconoce los métodos que el dueño marcó como contraentrega', function () {
    ($this->in)(fn () => $this->site->forceFill(['settings' => ['cod_gateways' => ['cod', 'envia_cod']] + ($this->site->settings ?? [])])->save());
    $this->actingAs($this->owner)->postJson($this->api('/library/cod_confirm'), ['activate' => true])->assertCreated()->assertJsonPath('status', 'active');
    $order = fn (string $method, $contact) => $this->flowEvent('order.created', ['order' => ['order_id' => '1', 'payment_method' => ['id' => $method, 'title' => $method]]], $contact);
    [$luis, $eva] = [$this->flowContact('luis@ejemplo.com', '+573009998877'), $this->flowContact('eva@ejemplo.com', '+573009998866')];
    $order('wompi', $luis);
    $order('addi_cod', $luis);   // suena a contraentrega, pero el dueño no lo marcó
    expect(($this->runs)())->toHaveCount(0);
    $order('envia_cod', $luis);
    $order('cod', $eva);
    expect(($this->runs)()->pluck('contact_id')->all())->toBe([$luis->id, $eva->id]);
});
