<?php

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Listeners\AppointmentReply;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Actions\EnterFlow;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Jobs\EnterFlowJob;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Ingest\HubEvents;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Una automatización por cosa (0.84.0): dos citas, dos pedidos contraentrega o dos guías de la misma persona tienen cada uno
 * su recorrido y su mensaje, y lo que pasa con una no cierra el de la otra. Con lo que es de la persona (una visita, un lead),
 * sigue siendo una vez.
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->fakeCoupons();
    // El despachador deja la fila del mensaje, como el de verdad: la respuesta de la persona llega con ese mensaje.
    $this->fake = FakeMessageDispatcher::install()->respondWith(function (OutboundMessage $m): DispatchResult {
        $row = Message::query()->create([
            'workspace_id' => $m->workspaceId, 'contact_id' => $m->contactId, 'channel' => $m->channel->value, 'direction' => 'out', 'kind' => $m->kind->value,
            'source_type' => $m->sourceType, 'source_id' => $m->sourceId, 'flow_id' => $m->flowId, 'idempotency_key' => $m->idempotencyKey, 'status' => 'delivered',
            'provider_message_id' => 'wamid.'.Str::random(20), 'sent_at' => now(), 'queued_at' => now(),
            'channel_account_id' => ChannelAccount::query()->where('channel', $m->channel->value)->value('id'),
        ]);

        return DispatchResult::queued($row->id);
    });
});

function perObjectIn($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

function perObjectAt(string $at): CarbonImmutable
{
    return CarbonImmutable::parse($at, 'America/Bogota');
}

function perObjectLibrary($test, string $key): Flow
{
    return perObjectIn($test, function () use ($key) {
        $created = app(CreateFlowFromLibrary::class)->handle($key, true);
        expect($created['issues'])->toBe([])->and($created['activated'])->toBeTrue();

        return $created['flow'];
    });
}

/** @return list<FlowRun> del más viejo al más nuevo */
function perObjectRuns($test, ?Flow $flow = null): array
{
    return perObjectIn($test, fn () => FlowRun::query()->when($flow !== null, fn ($q) => $q->where('flow_id', $flow->id))->orderBy('started_at')->orderBy('id')->get()->all());
}

function perObjectTick($test): void
{
    $test->artisan('igr:flows:tick')->assertSuccessful();
}

function perObjectAppointment($test, string $at, ?Contact $contact = null): Appointment
{
    return perObjectIn($test, function () use ($test, $at, $contact) {
        $service = BookingService::query()->first() ?? BookingService::query()->create([
            'workspace_id' => $test->ws->id, 'name' => 'Limpieza dental', 'slug' => 'limpieza', 'duration_min' => 30, 'buffer_min' => 0,
            'price' => '120000', 'location' => 'onsite', 'min_notice_hours' => 1, 'max_days_ahead' => 60, 'active' => true,
        ]);
        $a = Appointment::query()->create([
            'workspace_id' => $test->ws->id, 'contact_id' => ($contact ?? $test->contact)->id, 'service_id' => $service->id, 'starts_at' => perObjectAt($at)->utc(),
            'ends_at' => perObjectAt($at)->addMinutes(30)->utc(), 'status' => 'booked', 'channel' => 'page', 'manage_token' => Str::random(40),
        ]);
        $test->flowEvent('appointment.booked', ['appointment_id' => $a->publicId(), 'service_id' => $service->publicId(), 'starts_at' => $a->starts_at->toIso8601ZuluString(), 'duration_min' => 30], $contact);

        return $a;
    });
}

/** La persona responde ese mensaje con el botón. */
function perObjectReply($test, Message $to, ?string $button): void
{
    app(HubEvents::class)->emit($test->ws, 'message.replied', $to->eventProperties() + array_filter(['button_payload' => $button]), $to->contact_id);
}

/** @return list<Message> */
function perObjectMessages($test): array
{
    return perObjectIn($test, fn () => Message::query()->where('direction', 'out')->orderBy('created_at')->orderBy('id')->get()->all());
}

/** @param array<string, mixed> $attrs */
function perObjectOrder($test, string $number, array $attrs = []): Order
{
    return perObjectIn($test, fn () => Order::query()->create($attrs + [
        'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => $number, 'number' => $number, 'contact_id' => $test->contact->id,
        'status' => 'pending', 'is_paid' => false, 'currency' => 'COP', 'total' => '85000.00', 'total_ws' => '85000.00', 'refunded' => '0.00',
    ]));
}

it('dos citas de la misma persona reciben cada una su recordatorio, y confirmar una no cierra la otra', function () {
    $this->travelTo(perObjectAt('2026-11-09 09:00:00'));
    $flow = perObjectLibrary($this, 'appointment_confirmation');
    $first = perObjectAppointment($this, '2026-11-12 10:00:00');
    $second = perObjectAppointment($this, '2026-11-20 10:00:00');
    expect(perObjectRuns($this, $flow))->toHaveCount(2);

    $this->travelTo(perObjectAt('2026-11-10 10:01:00'));
    perObjectTick($this);
    expect($this->fake->dispatched)->toHaveCount(1);
    perObjectIn($this, fn () => app(ChangeAppointment::class)->mark($this->ws, $first->refresh(), 'confirmed', 'contact'));
    [$a, $b] = perObjectRuns($this, $flow);
    expect($a->exit_reason)->toBe('goal_reached')->and($b->isLive())->toBeTrue();

    $this->travelTo(perObjectAt('2026-11-18 10:01:00'));
    perObjectTick($this);
    expect($this->fake->dispatched)->toHaveCount(2)
        ->and($this->fake->dispatched[1]->context['cita']['id'] ?? $second->publicId())->toBe($second->publicId())
        ->and($this->fake->dispatched[1]->idempotencyKey)->toStartWith('run:'.$b->id.':');
});

it('la misma cita no entra dos veces, y lo que es de la persona sigue siendo una sola vez', function () {
    $this->travelTo(perObjectAt('2026-11-09 09:00:00'));
    $flow = perObjectLibrary($this, 'appointment_confirmation');
    $a = perObjectAppointment($this, '2026-11-20 10:00:00');
    $this->flowEvent('appointment.booked', ['appointment_id' => $a->publicId(), 'service_id' => 'bs_x', 'starts_at' => $a->starts_at->toIso8601ZuluString(), 'duration_min' => 30]);
    expect(perObjectRuns($this, $flow))->toHaveCount(1);

    $visits = perObjectIn($this, function () {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Visitas', 'trigger' => ['type' => 'event', 'event' => 'product.viewed', 'filters' => []], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w', 'type' => 'wait', 'config' => ['duration' => ['value' => 1, 'unit' => 'days']]]], 'edges' => [['from' => 'trigger', 'to' => 'w']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow;
    });
    $this->flowEvent('product.viewed', ['product_id' => '1']);
    $this->flowEvent('product.viewed', ['product_id' => '2']);
    expect(perObjectRuns($this, $visits))->toHaveCount(1);
});

it('dos pedidos contraentrega piden cada uno su confirmación y la respuesta confirma solo el suyo', function () {
    $this->travelTo(perObjectAt('2026-11-17 10:00:00'));
    $flow = perObjectLibrary($this, 'cod_confirm');
    $cod = fn (string $id) => $this->orderSnapshot(['order_id' => $id, 'number' => $id, 'payment_method' => ['id' => 'cod', 'title' => 'Contraentrega']]);
    $this->flowEvent('order.created', ['order' => $cod('501')]);
    $this->travel(2)->hours();
    $this->flowEvent('order.created', ['order' => $cod('502')]);
    $messages = perObjectMessages($this);
    expect($messages)->toHaveCount(2)->and(perObjectRuns($this, $flow))->toHaveCount(2);

    // Toca «Confirmo» en el mensaje del segundo: el primero sigue esperando su respuesta.
    perObjectReply($this, $messages[1], 'cod_confirm');
    [$first, $second] = perObjectRuns($this, $flow);
    expect($second->status)->toBe('completed')->and($first->status)->toBe('waiting');

    // Tocar otra vez el botón del que ya respondió tampoco confirma el otro.
    perObjectReply($this, $messages[1], 'cod_confirm');
    expect(perObjectRuns($this, $flow)[0]->status)->toBe('waiting');

    perObjectReply($this, $messages[0], 'cod_cancel');
    expect(perObjectRuns($this, $flow)[0]->status)->toBe('completed');
});

it('una respuesta que no se sabe a qué mensaje es cuenta para el último recorrido, no para los dos', function () {
    $this->travelTo(perObjectAt('2026-11-17 10:00:00'));
    $flow = perObjectLibrary($this, 'cod_confirm');
    foreach (['501', '502'] as $id) {
        $this->flowEvent('order.created', ['order' => $this->orderSnapshot(['order_id' => $id, 'number' => $id, 'payment_method' => ['id' => 'cod', 'title' => 'Contraentrega']])]);
    }
    app(HubEvents::class)->emit($this->ws, 'message.replied', ['message_id' => 'msg_01JD', 'channel' => 'whatsapp', 'kind' => 'utility', 'source_type' => 'inbox', 'button_payload' => 'cod_confirm'], $this->contact->id);
    expect(array_map(fn (FlowRun $r) => $r->status, perObjectRuns($this, $flow)))->toBe(['waiting', 'completed']);
});

it('dos guías que salen a la vez dejan dos avisos en la cola', function () {
    $this->travelTo(perObjectAt('2026-11-17 10:00:00'));
    $flow = perObjectLibrary($this, 'shipment_updates');
    $shipment = fn (string $id, string $guide) => ['shipment_id' => $id, 'order_id' => '1055', 'number' => '1055', 'status' => 'shipped', 'carrier' => 'Servientrega', 'tracking_number' => $guide, 'source' => 'store'];
    $jobs = [];
    Bus::fake([EnterFlowJob::class]);
    $this->flowEvent('shipment.status_changed', $shipment('01JSHIPMENTUNO', 'SV1'));
    $this->flowEvent('shipment.status_changed', $shipment('01JSHIPMENTDOS', 'SV2'));
    $this->flowEvent('shipment.status_changed', $shipment('01JSHIPMENTDOS', 'SV2'));
    $jobs = Bus::dispatched(EnterFlowJob::class);
    expect($jobs->map(fn (EnterFlowJob $j) => $j->uniqueId())->unique())->toHaveCount(2);

    // Aunque el primero siga esperando (el canal se cayó), el segundo sale.
    foreach ($jobs->unique(fn (EnterFlowJob $j) => $j->uniqueId()) as $job) {
        perObjectIn($this, fn () => $job->handle(app(EnterFlow::class)));
        perObjectIn($this, fn () => FlowRun::query()->where('flow_id', $flow->id)->update(['status' => 'waiting']));
    }
    expect(perObjectRuns($this, $flow))->toHaveCount(2);
});

it('con dos pagos pendientes, pagar uno cierra solo el suyo y otra compra cuenta una sola vez', function () {
    $this->travelTo(perObjectAt('2026-11-17 10:00:00'));
    $flow = perObjectIn($this, function () {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Pagos', 'trigger' => ['type' => 'event', 'event' => 'order.created', 'filters' => []], 'goal' => ['event' => 'order.paid', 'filters' => []],
            'reentry_policy' => ['mode' => 'always'], 'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w', 'type' => 'wait', 'config' => ['duration' => ['value' => 2, 'unit' => 'days']]]], 'edges' => [['from' => 'trigger', 'to' => 'w']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow;
    });
    foreach (['601', '602', '603'] as $id) {
        perObjectOrder($this, $id);
        $this->flowEvent('order.created', ['order' => $this->orderSnapshot(['order_id' => $id, 'number' => $id])]);
        $this->travel(1)->minutes();
    }
    $this->flowEvent('order.paid', ['order' => $this->orderSnapshot(['order_id' => '601', 'number' => '601'])]);
    expect(array_map(fn (FlowRun $r) => $r->exit_reason, perObjectRuns($this, $flow)))->toBe(['goal_reached', null, null]);

    // Un pedido que ninguna llevaba (hecho en el local): lo cuenta la última, no las dos.
    perObjectOrder($this, '700', ['is_paid' => true, 'status' => 'processing']);
    $this->flowEvent('order.paid', ['order' => $this->orderSnapshot(['order_id' => '700', 'number' => '700'])]);
    expect(array_map(fn (FlowRun $r) => $r->exit_reason, perObjectRuns($this, $flow)))->toBe(['goal_reached', null, 'goal_reached']);

    // Cancelar otro pedido no le hace nada a la que queda.
    $this->flowEvent('order.cancelled', ['order' => $this->orderSnapshot(['order_id' => '700', 'number' => '700', 'status' => 'cancelled'])]);
    expect(perObjectRuns($this, $flow)[1]->isLive())->toBeTrue();
});

it('confirmar una cita que no lleva ningún recorrido no cierra el de otra; volver a agendar sí cuenta para quien no asistió', function () {
    $this->travelTo(perObjectAt('2026-11-09 09:00:00'));
    $confirm = perObjectLibrary($this, 'appointment_confirmation');
    perObjectAppointment($this, '2026-11-20 10:00:00');
    // Una cita de antes de encender la automatización.
    app(HubEvents::class)->emit($this->ws, 'appointment.confirmed', ['appointment_id' => 'ap_01JAAAAAAAAAAAAAAAAAAAAAAA', 'service_id' => 'bs_x', 'starts_at' => now()->addDay()->toIso8601ZuluString(), 'by' => 'contact'], $this->contact->id);
    expect(perObjectRuns($this, $confirm)[0]->isLive())->toBeTrue();

    $noShow = perObjectLibrary($this, 'no_show_recovery');
    $this->flowEvent('appointment.no_show', ['appointment_id' => 'ap_01JBBBBBBBBBBBBBBBBBBBBBBB', 'service_id' => 'bs_x']);
    expect(perObjectRuns($this, $noShow)[0]->isLive())->toBeTrue();
    perObjectAppointment($this, '2026-11-25 10:00:00');
    expect(perObjectRuns($this, $noShow)[0]->exit_reason)->toBe('goal_reached');
});

it('al unir dos perfiles, cada cita sigue con su recorrido y lo repetido se cierra', function () {
    $this->travelTo(perObjectAt('2026-11-09 09:00:00'));
    $flow = perObjectLibrary($this, 'appointment_confirmation');
    $other = $this->flowContact('otra@ejemplo.com', '+573009998877');
    perObjectAppointment($this, '2026-11-20 10:00:00');
    perObjectAppointment($this, '2026-11-25 10:00:00', $other);
    perObjectIn($this, fn () => app(MergeContacts::class)->handle($this->contact->refresh(), $other->refresh(), 'manual'));
    $runs = perObjectRuns($this, $flow);
    expect(array_map(fn (FlowRun $r) => $r->isLive(), $runs))->toBe([true, true])
        ->and(array_unique(array_map(fn (FlowRun $r) => $r->contact_id, $runs)))->toHaveCount(1);
});

it('«Confirmo» en el mensaje de una cita confirma esa, no la más próxima', function () {
    $this->travelTo(perObjectAt('2026-11-09 09:00:00'));
    perObjectLibrary($this, 'appointment_confirmation');
    $first = perObjectAppointment($this, '2026-11-12 10:00:00');
    $second = perObjectAppointment($this, '2026-11-12 15:00:00');
    $this->travelTo(perObjectAt('2026-11-10 15:01:00'));
    perObjectTick($this);
    $ofSecond = collect(perObjectMessages($this))->first(fn (Message $m) => str_contains((string) $m->idempotency_key, perObjectRuns($this)[1]->id));
    perObjectIn($this, function () use ($ofSecond) {
        $in = Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel' => 'whatsapp', 'channel_account_id' => $ofSecond->channel_account_id,
            'provider' => 'meta_cloud', 'direction' => 'in', 'source_type' => 'inbox', 'kind' => 'service', 'status' => 'delivered',
            'payload' => ['type' => 'button', 'text' => 'Confirmo', 'button_payload' => 'appt_confirm', 'context_id' => $ofSecond->provider_message_id]]);
        app(AppointmentReply::class)->handle(new InboundMessageReceived($this->ws->id, $in->id, null, $this->contact->id, false));
    });
    expect($first->refresh()->status)->toBe('booked')->and($second->refresh()->status)->toBe('confirmed');
});
