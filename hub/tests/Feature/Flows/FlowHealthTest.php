<?php

use App\Analytics\Ch;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Health\FlowHealth;
use App\Domain\Flows\Health\FlowSilence;
use App\Domain\Flows\Health\ReviewFlowHealth;
use App\Domain\Flows\Jobs\ReviewFlowHealthJob;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\HealthFixtures;

/*
 * «Dejó de enviar» (0.89.0, docs/diseno/se-mantiene-solo.md §3.2): cuándo se dice, cuándo no, a quién se le avisa y cómo se quita solo.
 */

uses(HealthFixtures::class);

beforeEach(fn () => $this->healthWorld());

it('avisa una vez cuando deja de entrar gente a su ritmo, y se quita solo cuando vuelve', function () {
    $flow = $this->liveFlow();
    $this->entered($flow, $this->daily($this->bogota('2026-11-20 11:00')));
    // Entran otras cosas al negocio: la tienda sigue vendiendo.
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-11-25 15:00')]]);
    $admin = User::factory()->create();
    $agent = User::factory()->create();
    $this->ws->users()->attach($admin->id, ['role' => 'admin', 'created_at' => now(), 'updated_at' => now()]);
    $this->ws->users()->attach($agent->id, ['role' => 'agent', 'created_at' => now(), 'updated_at' => now()]);

    $this->review();
    $check = $this->check($flow);
    expect($check->state)->toBe(FlowHealth::STOPPED)->and($check->cause)->toBe(FlowSilence::NO_EVENTS)->and($check->alarm)->toBeTrue()
        ->and($check->since->equalTo($this->bogota('2026-11-20 11:00')))->toBeTrue();
    $notices = $this->stopNotices();
    expect($notices)->toHaveCount(2)->and($notices->pluck('user_id')->sort()->values()->all())->toBe(collect([$this->owner->id, $admin->id])->sort()->values()->all())
        ->and($notices[0]->title)->toBe('«Carrito» dejó de enviar')
        ->and($notices[0]->body)->toStartWith('No ha llegado ningún carrito abandonado desde el 20 de noviembre. Agrega un producto en tu tienda')
        ->and($notices[0]->url)->toBe('/w/'.$this->ws->publicId().'/flujos/'.$flow->publicId());

    // Otro día sigue igual: ni otro aviso ni otra fecha.
    $this->travelTo($this->bogota('2026-11-28 05:20'));
    $this->siteWorks();
    $this->review();
    expect($this->stopNotices())->toHaveCount(2)->and($this->check($flow)->noticed_at->equalTo($check->noticed_at))->toBeTrue();

    // Vuelve a entrar alguien: la entrada misma pide la revisión, que quita el aviso.
    $this->flowEvent('cart.abandoned', $this->cartProps());
    expect($this->lastRun($flow)->started_at->isToday())->toBeTrue()
        ->and($this->check($flow)->state)->toBe(FlowHealth::WORKING)->and($this->stopNotices())->toHaveCount(0);

    // Y si vuelve a parar, avisa otra vez; ahora espera más del doble de los ocho días que estuvo quieta.
    $this->travelTo($this->bogota('2026-12-16 05:20'));
    $this->siteWorks();
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-12-15 15:00')]]);
    $this->review();
    expect($this->stopNotices())->toHaveCount(2);
});

it('no se alarma con lo que no tiene un ritmo', function (callable $make) {
    $flow = $make($this);
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-11-25 15:00')]]);
    $this->review();
    expect($this->check($flow)->state)->not->toBe(FlowHealth::STOPPED)->and($this->stopNotices())->toHaveCount(0);
})->with([
    'cumpleaños' => function ($t) {
        $flow = $t->liveFlow(['type' => 'date', 'attribute' => 'birthday', 'hour' => 9], 'Cumpleaños');
        $t->entered($flow, $t->daily($t->bogota('2026-11-10 09:00')), ['trigger_key' => null]);
        DB::table('flow_runs')->where('flow_id', $flow->id)->update(['trigger_key' => DB::raw("CONCAT('date:', contact_id, ':2026')")]);

        return $flow;
    },
    'un valor del cliente' => function ($t) {
        $flow = $t->liveFlow(['type' => 'threshold', 'metric' => 'orders_count', 'operator' => 'gte', 'value' => 5], 'Fieles');
        $t->entered($flow, $t->daily($t->bogota('2026-11-10 09:00')));
        DB::table('flow_runs')->where('flow_id', $flow->id)->update(['trigger_key' => DB::raw("CONCAT('threshold:', contact_id)")]);

        return $flow;
    },
    'a mano' => function ($t) {
        $flow = $t->liveFlow(['type' => 'manual'], 'A mano');
        $t->entered($flow, $t->daily($t->bogota('2026-11-10 09:00')));
        DB::table('flow_runs')->where('flow_id', $flow->id)->update(['trigger_key' => DB::raw("CONCAT('manual:lote:', contact_id)")]);

        return $flow;
    },
    'encendida hace menos de dos semanas' => function ($t) {
        $flow = $t->liveFlow(days: 13);
        $t->entered($flow, array_merge(...array_map(fn (int $d) => [$t->bogota("2026-11-$d 10:00"), $t->bogota("2026-11-$d 16:00")], range(14, 19))));

        return $flow;
    },
    'vuelta a encender hace unos días' => function ($t) {
        $flow = $t->liveFlow();
        $t->entered($flow, $t->daily($t->bogota('2026-11-05 11:00')));
        $flow->forceFill(['resumed_at' => $t->bogota('2026-11-20 09:00')])->save();

        return $flow;
    },
    'casi nadie la cumple' => function ($t) {
        $flow = $t->liveFlow();
        $t->entered($flow, [$t->bogota('2026-09-20 11:00'), $t->bogota('2026-10-02 11:00'), $t->bogota('2026-10-20 11:00'), $t->bogota('2026-11-01 11:00'), $t->bogota('2026-11-09 11:00')]);

        return $flow;
    },
    'una vez al mes' => function ($t) {
        $flow = $t->liveFlow(days: 300);
        $t->entered($flow, array_map(fn (int $m) => $t->bogota("2026-$m-05 11:00"), range(2, 10)));

        return $flow;
    },
    'dos por semana y lleva cinco días' => function ($t) {
        $flow = $t->liveFlow();
        $t->entered($flow, $t->daily($t->bogota('2026-11-21 11:00'), 56, 4));

        return $flow;
    },
    'publicada otra vez ayer' => function ($t) {
        $flow = $t->liveFlow();
        $t->entered($flow, $t->daily($t->bogota('2026-11-10 11:00')));
        DB::table('flow_versions')->where('flow_id', $flow->id)->update(['published_at' => now()->subDay()]);

        return $flow;
    },
    'antes empezaba con otra cosa' => function ($t) {
        $flow = $t->liveFlow();
        $t->entered($flow, $t->daily($t->bogota('2026-11-08 11:00')));
        // Desde el 9 de noviembre empieza con otro evento: lo que entraba antes no dice nada de este.
        DB::table('flow_versions')->where('flow_id', $flow->id)->update(['settings' => json_encode(['trigger' => ['type' => 'event', 'event' => 'order.paid']])]);
        DB::table('flow_versions')->insert(['id' => $id = strtoupper((string) Str::ulid()), 'workspace_id' => $flow->workspace_id, 'flow_id' => $flow->id, 'version' => 2,
            'graph' => DB::table('flow_versions')->where('flow_id', $flow->id)->value('graph'), 'settings' => json_encode(['trigger' => $flow->trigger]), 'published_at' => $t->bogota('2026-11-09 10:00')->utc(), 'created_at' => now(), 'updated_at' => now()]);
        $flow->forceFill(['current_version_id' => $id])->save();

        return $flow;
    },
]);

it('lo pausado, los borradores y lo que espera a Meta no entran en la revisión', function () {
    $paused = $this->liveFlow(name: 'Pausada');
    $this->entered($paused, $this->daily($this->bogota('2026-11-20 11:00')));
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-11-25 15:00')]]);
    $this->review();
    expect($this->stopNotices())->toHaveCount(1);

    // La pausan: deja de contar y su aviso se va en la siguiente revisión.
    $this->in(fn () => app(ChangeFlowStatus::class)->handle($paused, Flow::PAUSED));
    $this->review();
    expect($this->check($paused))->toBeNull()->and($this->stopNotices())->toHaveCount(0);
});

it('no se alarma si el negocio cerró unos días, y sí si pasa más de una semana sin nada', function () {
    $flow = $this->liveFlow('order.created', 'Gracias');
    $this->entered($flow, $this->daily($this->bogota('2026-11-20 11:00')));
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-11-20 11:00')]]);
    // Seis días sin que entre nada a todo el negocio.
    $this->review();
    expect($this->check($flow)->state)->toBe(FlowHealth::WORKING);

    $this->travelTo($this->bogota('2026-11-28 12:00'));
    $this->siteWorks();
    $this->review();
    expect($this->check($flow)->state)->toBe(FlowHealth::STOPPED)->and($this->check($flow)->cause)->toBe(FlowSilence::QUIET)
        ->and($this->stopNotices()[0]->body)->toBe('Desde el 20 de noviembre no ha entrado nada al negocio: ni pedidos, ni formularios, ni mensajes. Si cerraste unos días, es normal. Si no, abre tu web y haz una prueba.');
});

it('los días cerrados de la agenda no cuentan', function () {
    $flow = $this->liveFlow('lead.created', 'Solicitudes');
    $this->entered($flow, $this->daily($this->bogota('2026-11-20 11:00')));
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-11-25 15:00')]]);
    $closed = array_map(fn (int $d) => ['date' => "2026-11-$d", 'closed' => true], range(21, 24));
    DB::table('booking_availability')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'staff_id' => null, 'weekday' => 1, 'start_time' => '08:00', 'end_time' => '18:00', 'exceptions' => json_encode($closed), 'created_at' => now(), 'updated_at' => now()]);
    $this->review();
    expect($this->check($flow)->state)->not->toBe(FlowHealth::STOPPED);
});

it('no se alarma si el año pasado también paró por estas fechas', function () {
    $flow = $this->liveFlow(days: 500);
    // El año pasado paró del 19 de noviembre al 6 de diciembre.
    $this->entered($flow, [...$this->daily($this->bogota('2025-11-19 11:00')), ...$this->daily($this->bogota('2026-01-10 11:00'), 35)]);
    $this->entered($flow, $this->daily($this->bogota('2026-11-18 11:00')));
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-11-25 15:00')]]);
    $this->review();
    expect($this->check($flow)->state)->toBe(FlowHealth::WORKING)->and($this->check($flow)->facts['season'])->toBeTrue();

    // Si dura mucho más que la del año pasado, sí.
    $this->travelTo($this->bogota('2026-12-22 05:20'));
    $this->siteWorks();
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-12-21 15:00')]]);
    $this->review();
    expect($this->check($flow)->state)->toBe(FlowHealth::STOPPED);
});

it('si la web dejó de mandar datos sale un aviso que dice cuántas esperan, no uno por cada una', function () {
    $flows = [];
    foreach (['cart.abandoned' => 'Carrito', 'order.paid' => 'Gracias', 'form.submitted' => 'Formulario'] as $event => $name) {
        $flows[$name] = $this->liveFlow($event, $name);
        $this->entered($flows[$name], $this->daily($this->bogota('2026-11-20 11:00')));
    }
    // Esta entra una vez por semana: su ritmo todavía no se rompe, pero depende de lo mismo.
    $flows['Devoluciones'] = $this->liveFlow('order.refunded', 'Devoluciones');
    $this->entered($flows['Devoluciones'], $this->daily($this->bogota('2026-11-19 11:00'), 56, 7));
    // Y esta no depende de la web.
    $flows['Cumpleaños'] = $this->liveFlow(['type' => 'date', 'attribute' => 'birthday', 'hour' => 9], 'Cumpleaños');
    $this->siteSilentSince($this->bogota('2026-11-20 12:00'));

    $this->review();
    expect(array_map(fn (Flow $f) => $this->check($f)->state, $flows))->toBe(['Carrito' => 'stopped', 'Gracias' => 'stopped', 'Formulario' => 'stopped', 'Devoluciones' => 'stopped', 'Cumpleaños' => 'waiting'])
        ->and($this->check($flows['Carrito'])->cause)->toBe(FlowSilence::SITE)->and($this->check($flows['Devoluciones'])->alarm)->toBeFalse();
    $notices = $this->stopNotices();
    expect($notices)->toHaveCount(1)->and($notices[0]->title)->toBe('4 automatizaciones dejaron de enviar por lo mismo')
        ->and($notices[0]->body)->toBe('Tu web tienda.co no manda datos desde el 20 de noviembre. Revisa que la web abra y que el plugin Imagina Growth siga activo.')
        ->and($notices[0]->url)->toBe('/w/'.$this->ws->publicId().'/flujos?estado=stopped');

    // Días después se rompe también el ritmo de la semanal: ya estaba en ese aviso.
    $this->travelTo($this->bogota('2026-12-06 05:20'));
    $this->review();
    expect($this->check($flows['Devoluciones'])->alarm)->toBeTrue()->and($this->stopNotices())->toHaveCount(1);
});

it('si hay varias causas a la vez, un solo aviso las cuenta', function () {
    $cart = $this->liveFlow('cart.abandoned', 'Carrito');
    $lead = $this->liveFlow('lead.created', 'Solicitudes');
    foreach ([$cart, $lead] as $flow) {
        $this->entered($flow, $this->daily($this->bogota('2026-11-20 11:00')));
    }
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-11-25 15:00')]]);
    $this->review();
    expect($this->stopNotices())->toHaveCount(1)->and($this->stopNotices()[0]->title)->toBe('2 automatizaciones dejaron de enviar')
        ->and($this->stopNotices()[0]->body)->toContain('«Carrito»: No ha llegado ningún carrito abandonado desde el 20 de noviembre.')->toContain('«Solicitudes»: No ha llegado ninguna solicitud nueva desde el 20 de noviembre.');

    // Vuelve una: el aviso sigue mientras la otra esté parada.
    $this->flowEvent('cart.abandoned', $this->cartProps());
    expect($this->check($cart)->state)->toBe(FlowHealth::WORKING)->and($this->stopNotices())->toHaveCount(1);
});

it('si no se pudieron leer los eventos no dice nada, y lo que ya se sabía queda igual', function () {
    $known = $this->liveFlow();
    $this->entered($known, $this->daily($this->bogota('2026-11-16 11:00')));
    $this->review();
    $before = $this->check($known)->only(['state', 'cause', 'facts', 'alarm']);
    expect($before['state'])->toBe('stopped')->and($this->stopNotices())->toHaveCount(1);

    $new = $this->liveFlow('order.paid', 'Pedidos');
    $this->entered($new, $this->daily($this->bogota('2026-11-16 11:00')));
    app()->bind(Ch::class, fn () => new Ch('http://127.0.0.1:1', 'nada', 'nadie', '', 1));
    $this->in(fn () => app(ReviewFlowHealth::class)->handle($this->ws));
    expect($this->check($new))->toBeNull()
        ->and($this->check($known)->only(['state', 'cause', 'facts', 'alarm']))->toBe($before)
        ->and($this->stopNotices())->toHaveCount(1);
});

it('el comando encola una revisión por negocio con automatizaciones encendidas', function () {
    $this->liveFlow();
    $other = $this->workspaceFor($this->userWith2fa());
    Queue::fake([ReviewFlowHealthJob::class]);
    $this->artisan('igr:flows:health')->assertSuccessful();
    Queue::assertPushed(ReviewFlowHealthJob::class, 1);
    Queue::assertPushed(ReviewFlowHealthJob::class, fn (ReviewFlowHealthJob $job): bool => $job->workspaceId() === $this->ws->id && $job->queue === 'analytics');
    expect(FlowHealthCheck::withoutWorkspaceScope()->where('workspace_id', $other->id)->count())->toBe(0);
});

it('«Es normal» quita el aviso de todas las que dependen de lo mismo y no insiste hasta que vuelva a entrar alguien', function () {
    $cart = $this->liveFlow('cart.abandoned', 'Carrito');
    $paid = $this->liveFlow('order.paid', 'Gracias');
    $weekly = $this->liveFlow('order.refunded', 'Devoluciones');
    $lead = $this->liveFlow('lead.created', 'Solicitudes');
    foreach ([$cart, $paid, $lead] as $flow) {
        $this->entered($flow, $this->daily($this->bogota('2026-11-20 11:00')));
    }
    $this->entered($weekly, $this->daily($this->bogota('2026-11-19 11:00'), 56, 7));
    $this->arrivedEvents('whatsapp.inbound', [['at' => $this->bogota('2026-11-25 15:00')]]);
    $this->review();
    expect($this->healthOf($cart))->toMatchArray(['state' => 'stopped', 'can_accept' => true])->and($this->healthOf($weekly)['state'])->toBe('working');

    $this->actingAs($this->owner)->postJson($this->api('/'.$cart->publicId().'/health/accept'))->assertOk()->assertJsonPath('accepted', 3)
        ->assertJsonPath('health.state', 'working')->assertJsonPath('health.message', '2 personas en los últimos 7 días');
    // Las de pedidos y carritos, también la semanal que todavía no se había dado por parada; las solicitudes son otra cosa.
    expect($this->healthOf($paid)['state'])->toBe('working')->and($this->healthOf($lead)['state'])->toBe('stopped')->and($this->stopNotices())->toHaveCount(1)
        ->and(DB::table('audit_logs')->where('action', 'flow.health_accepted')->value('user_id'))->toBe($this->owner->id);

    // Tres semanas después sigue igual: se queda callada, y lo dice.
    $this->travelTo($this->bogota('2026-12-16 05:20'));
    $this->siteWorks();
    $this->arrivedEvents('whatsapp.inbound', [['at' => $this->bogota('2026-12-15 15:00')]]);
    $this->review();
    expect($this->healthOf($cart))->toMatchArray(['state' => 'working', 'message' => '5 personas en los últimos 30 días'])->and($this->healthOf($weekly)['state'])->toBe('working');
    $this->travelTo($this->bogota('2026-12-23 05:20'));
    $this->siteWorks();
    $this->arrivedEvents('whatsapp.inbound', [['at' => $this->bogota('2026-12-22 15:00')]]);
    $this->review();
    expect($this->healthOf($cart))->toMatchArray(['state' => 'waiting', 'message' => 'La última persona entró el 20 de noviembre. Quedó marcado que es normal.'])
        ->and($this->check($weekly)->state)->toBe(FlowHealth::WAITING)->and($this->stopNotices())->toHaveCount(1);

    // Aceptar lo que ya no está parado no hace nada.
    $this->actingAs($this->owner)->postJson($this->api('/'.$cart->publicId().'/health/accept'))->assertOk()->assertJsonPath('accepted', 0);
});

it('volver a encenderla, publicar otra versión o que entre alguien quita lo que dijo la última revisión', function () {
    $flow = $this->liveFlow();
    $this->entered($flow, $this->daily($this->bogota('2026-11-20 11:00')));
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-11-25 15:00')]]);
    $this->review();
    expect($this->healthOf($flow)['state'])->toBe('stopped');
    $this->travel(5)->minutes();

    $this->in(function () use ($flow): void {
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::PAUSED);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);
    });
    expect($this->healthOf($flow)['state'])->toBe('working');
    $flow->forceFill(['resumed_at' => now()->subDays(90)])->save();
    expect($this->healthOf($flow)['state'])->toBe('stopped');
    DB::table('flow_versions')->where('id', $flow->current_version_id)->update(['published_at' => now()]);
    expect($this->healthOf($flow)['state'])->toBe('working');
    DB::table('flow_versions')->where('id', $flow->current_version_id)->update(['published_at' => now()->subDays(90)]);
    expect($this->healthOf($flow)['state'])->toBe('stopped');
    $this->entered($flow, [now()->toImmutable()]);
    expect($this->healthOf($flow))->toMatchArray(['state' => 'working', 'message' => '3 personas en los últimos 7 días', 'cause' => null, 'action' => null]);
});

it('funciona a medias: la mitad no recibe nada, y dice por qué', function () {
    $flow = $this->liveFlow();
    $people = $this->entered($flow, array_map(fn (int $i) => now()->toImmutable()->subHours($i * 3), range(1, 30)));
    $runs = $this->in(fn () => FlowRun::query()->where('flow_id', $flow->id)->pluck('id', 'contact_id'));
    $step = fn (string $contact, string $outcome, array $details): bool => DB::table('flow_run_steps')->insert(['workspace_id' => $flow->workspace_id, 'run_id' => $runs[$contact], 'node_id' => 'em1', 'attempt' => 1, 'outcome' => $outcome, 'details' => json_encode($details), 'executed_at' => now()]);
    foreach ($people as $i => $contact) {
        $step($contact, $i < 12 ? 'sent' : 'denied', $i < 12 ? ['channel' => 'email'] : ['channel' => 'email', 'reason' => 'no_consent']);
    }
    $this->review();
    expect($this->healthOf($flow))->toMatchArray(['state' => 'review', 'cause' => 'not_reached', 'message' => '18 de 30 personas no recibieron nada en los últimos 30 días: no dieron permiso para correo.',
        'hint' => 'Pide el permiso en tus formularios y en el pago.', 'action' => ['label' => 'Pedir permiso', 'path' => 'en-el-sitio'], 'can_accept' => false])
        ->and($this->stopNotices())->toHaveCount(0);

    // Con dos motivos dice el que más pesa y cuántas son.
    DB::table('flow_run_steps')->where('run_id', $runs[$people[29]])->update(['details' => json_encode(['channel' => 'email', 'reason' => 'no_address'])]);
    $this->review();
    expect($this->healthOf($flow)['message'])->toBe('18 de 30 personas no recibieron nada en los últimos 30 días. 17 de ellas no dieron permiso para correo.');

    // Quien ya había comprado, o está reclamando (0.91.0), no cuenta: no había que escribirle. Quedan menos de 20 y no se dice nada.
    foreach (['already_bought' => 12, 'open_case' => 18] as $why => $from) {
        DB::table('flow_run_steps')->whereIn('run_id', array_map(fn (string $c) => $runs[$c], array_slice($people, $from, 6)))->update(['details' => json_encode(['channel' => 'email', 'reason' => $why])]);
    }
    $this->review();
    expect($this->healthOf($flow))->toMatchArray(['state' => 'working', 'message' => '30 personas en los últimos 7 días']);
});

it('funciona a medias: uno de cada cinco mensajes no llega', function () {
    $flow = $this->liveFlow();
    $this->entered($flow, [now()->toImmutable()->subHours(2)]);
    DB::table('messages')->insert(array_map(fn (int $i): array => ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $flow->workspace_id, 'contact_id' => $this->contact->id, 'flow_id' => $flow->id, 'channel' => 'email', 'direction' => 'out', 'source_type' => 'flow',
        'kind' => 'marketing', 'status' => $i <= 5 ? 'bounced' : 'delivered', 'error_code' => $i <= 5 ? 'bounced' : null, 'created_at' => now()->subDays(2), 'updated_at' => now()], range(1, 20)));
    $this->review();
    $health = $this->healthOf($flow);
    expect($health)->toMatchArray(['state' => 'review', 'cause' => 'failing', 'action' => ['label' => 'Ver los resultados', 'path' => 'flujos/'.$flow->publicId().'?resultados=1']])
        ->and($health['message'])->toStartWith('5 de 20 mensajes no llegaron en los últimos 30 días.');
    DB::table('messages')->where('flow_id', $flow->id)->where('status', 'bounced')->limit(2)->update(['status' => 'delivered']);
    $this->review();
    expect($this->healthOf($flow)['state'])->toBe('working');
});

it('si nada puede salir no está enviando; si sale por otro lado, funciona a medias', function () {
    $flow = $this->liveFlow();
    $this->entered($flow, [now()->toImmutable()->subHours(2)]);
    expect($this->healthOf($flow))->toMatchArray(['state' => 'working', 'message' => 'Una persona en los últimos 7 días', 'hint' => null, 'action' => null, 'can_accept' => false]);

    // Un WhatsApp y un correo: sin correo, la mitad sale.
    $both = $this->in(function (): Flow {
        $flow = $this->liveFlow('order.paid', 'Los dos');
        $graph = $flow->currentVersion()->graph;
        $graph['nodes'][] = ['id' => 'wa1', 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_post_purchase', 'kind' => 'marketing']];
        $graph['edges'][] = ['from' => 'em1', 'to' => 'wa1'];
        DB::table('flow_versions')->where('id', $flow->current_version_id)->update(['graph' => json_encode($graph)]);

        return $flow;
    });
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'email')->update(['status' => 'disconnected']);
    expect($this->healthOf($flow))->toMatchArray(['state' => 'stopped', 'cause' => 'channel', 'message' => 'No tienes conectado el correo, y sus mensajes salen por ahí.', 'action' => ['label' => 'Conectar', 'path' => 'conexiones']])
        ->and($this->healthOf($both))->toMatchArray(['state' => 'review', 'cause' => 'channel']);
});

it('si el número que eligió un paso ya no está, lo dice y lleva a ese paso', function () {
    $this->entered($flow = $this->liveFlow(), [now()->toImmutable()->subHours(2)]);
    $sends = fn (array $numbers) => $this->in(function () use ($flow, $numbers): void {
        $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []]], 'edges' => []];
        foreach ($numbers as $i => $number) {
            $graph['nodes'][] = ['id' => "wa{$i}", 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_post_purchase', 'kind' => 'marketing', 'channel_account_id' => $number]];
            $graph['edges'][] = ['from' => $i === 0 ? 'trigger' : 'wa'.($i - 1), 'to' => "wa{$i}"];
        }
        DB::table('flow_versions')->where('id', $flow->current_version_id)->update(['graph' => json_encode($graph)]);
    });
    $gone = PrefixedId::encode(ChannelAccount::ID_PREFIX, strtoupper((string) Str::ulid()));

    // El negocio tiene WhatsApp: lo que falta es el número elegido.
    $sends([$gone]);
    expect($this->healthOf($flow))->toMatchArray(['state' => 'stopped', 'cause' => 'channel', 'message' => 'El número de WhatsApp que elegiste ya no está conectado: elige otro o déjalo en automático.',
        'action' => ['label' => 'Elegir otro número', 'path' => 'flujos/'.$flow->publicId().'?paso=wa0']]);
    // El otro mensaje sí sale.
    $sends([null, $gone]);
    expect($this->healthOf($flow))->toMatchArray(['state' => 'review', 'action' => ['label' => 'Elegir otro número', 'path' => 'flujos/'.$flow->publicId().'?paso=wa1']]);
});
