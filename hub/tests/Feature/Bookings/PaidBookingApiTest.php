<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Holds\ConfirmPaidHold;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Notices\Jobs\NotifyAppointmentTeam;
use App\Domain\Notices\Models\Notice;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__.'/PaidBookingFixtures.php';

/*
 * Apartar, cobrar y devolver desde el panel, y el dinero (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.4, §8.5 y §11):
 * quién puede qué, las devoluciones a la vista y una venta que se cuenta una sola vez.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class]);
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo(CarbonImmutable::parse('2027-01-04 08:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->connectedSite($this->ws);
    $this->mailer = FakeMessageDispatcher::install();
    $this->chat = paidMessages();
    paidSetup($this);
    bookingHours($this->ws, start: '09:00', end: '17:00');
    $this->ana = bookingContact($this->ws);
    $this->at = CarbonImmutable::parse('2027-01-06 15:00', 'America/Bogota');
    $this->base = "/api/w/{$this->ws->publicId()}/bookings";
    $this->marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->body = ['contact_id' => $this->ana->publicId(), 'service_id' => $this->service->publicId(), 'start' => $this->at->utc()->toIso8601ZuluString()];
    // Una cita pagada para esa hora.
    $this->paid = function (?CarbonImmutable $at = null, string $id = '9001', array $request = []): Appointment {
        $held = paidBook($this, $this->ana, $at ?? $this->at, $request);
        paidPay($this, $held->link, $id);

        return bookingIn($this->ws, fn () => Appointment::query()->findOrFail($held->hold->id));
    };
    $this->notices = fn () => Queue::pushed(DeliverTeamNotice::class)->map(fn ($j) => $j->notice)->values()->all();
    $this->money = fn () => app(MoneyGenerated::class)->forWorkspace($this->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay());
});

it('desde el panel aparta la hora, manda el enlace y la agenda la muestra con sus conteos', function () {
    $made = $this->actingAs($this->marketing)->postJson("{$this->base}/appointments", $this->body)->assertCreated()
        ->assertJsonPath('sent_via', 'email')->assertJsonPath('hold.status', 'held')->assertJsonPath('hold.price', '80000.00')->assertJsonPath('hold.currency', 'COP')
        ->assertJsonPath('hold.processing', false)->assertJsonPath('hold.service.name', 'Soporte por horas')->assertJsonPath('hold.conversation_id', null)->json('hold');
    expect($made['id'])->toStartWith('hd_')->and($made['payment_url'])->toContain('mercadopago.com')->and(paidAppointments($this))->toBe([]);

    $list = fn (string $query) => $this->actingAs($this->owner)->getJson("{$this->base}/appointments?{$query}")->assertOk();
    $list('from=2027-01-04&to=2027-01-11')->assertJsonPath('data', [])->assertJsonPath('holds.0.id', $made['id'])->assertJsonPath('counts', ['held' => 1, 'unplaced' => 0, 'refund_due' => 0, 'balance' => 0]);
    $list('from=2027-02-01&to=2027-02-08')->assertJsonPath('holds', [])->assertJsonPath('counts.held', 1);
    // El filtro no depende de la fecha que se esté mirando.
    $list('payment=held')->assertJsonPath('holds.0.id', $made['id']);
    $list('payment=unplaced')->assertJsonPath('holds', [])->assertJsonPath('data', []);

    paidPay($this, bookingIn($this->ws, fn () => PaymentLink::query()->sole()));
    $row = $list('from=2027-01-04&to=2027-01-11')->assertJsonPath('holds', [])->assertJsonPath('counts.held', 0)->assertJsonPath('data.0.payment_status', 'paid')->json('data.0');
    $this->actingAs($this->marketing)->getJson("{$this->base}/appointments/{$row['id']}")->assertOk()->assertJsonPath('payment.status', 'paid')->assertJsonPath('payment.amount', '80000.00')
        ->assertJsonPath('payment.provider', 'Mercado Pago')->assertJsonPath('payment.method', 'PSE')->assertJsonPath('payment.payment_id', '9001');
});

it('si la persona está escribiendo, el enlace le llega por ese chat; por el chat de la web no', function () {
    $chat = paidChat($this, $this->ana);
    $this->actingAs($this->marketing)->postJson("{$this->base}/appointments", $this->body)->assertCreated()->assertJsonPath('sent_via', 'chat')->assertJsonPath('hold.conversation_id', $chat->publicId());
    expect($this->chat->sent)->toHaveCount(1)->and(paidMails($this))->toBe([]);

    // Un día después ya no: se manda por correo.
    $luis = bookingContact($this->ws, ['first_name' => 'Luis', 'email' => 'luis@example.com', 'phone' => '+573007654321']);
    bookingIn($this->ws, fn () => paidChat($this, $luis)->forceFill(['last_inbound_at' => now()->subHours(25), 'window_expires_at' => now()->subHour()])->save());
    $this->actingAs($this->marketing)->postJson("{$this->base}/appointments", ['contact_id' => $luis->publicId(), 'start' => $this->at->addHour()->utc()->toIso8601ZuluString()] + $this->body)
        ->assertCreated()->assertJsonPath('sent_via', 'email')->assertJsonPath('hold.conversation_id', null);

    // Por el chat de la web alguien pudo escribir el correo de otra persona: el enlace no se manda ahí.
    $eva = bookingContact($this->ws, ['first_name' => 'Eva', 'email' => 'eva@example.com', 'phone' => '+573009999999']);
    bookingIn($this->ws, function () use ($eva) {
        $web = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'identity' => 'web', 'status' => 'active']);
        paidChat($this, $eva)->forceFill(['channel_account_id' => $web->id])->save();
    });
    $this->actingAs($this->marketing)->postJson("{$this->base}/appointments", ['contact_id' => $eva->publicId(), 'start' => $this->at->subHour()->utc()->toIso8601ZuluString()] + $this->body)
        ->assertCreated()->assertJsonPath('sent_via', 'email')->assertJsonPath('hold.conversation_id', null);
});

it('agendar sin cobrar o saltarse la regla es de quien administra, con el motivo, y queda anotado', function () {
    $url = "{$this->base}/appointments";
    $this->actingAs($this->marketing)->postJson($url, $this->body + ['waive' => true, 'waive_reason' => 'Garantía'])->assertForbidden();
    $this->actingAs($this->marketing)->postJson($url, $this->body + ['skip_rule' => true])->assertForbidden();
    $this->actingAs($this->owner)->postJson($url, $this->body + ['waive' => true])->assertUnprocessable()->assertJsonValidationErrorFor('waive_reason');

    $this->actingAs($this->owner)->postJson($url, $this->body + ['waive' => true, 'waive_reason' => 'Garantía'])->assertCreated()->assertJsonPath('payment_status', 'waived');
    expect(paidAudits($this, 'appointment.'))->toContain('appointment.payment_waived')->and($this->mp->created())->toBe(0);

    // Solo para quien tiene la etiqueta: se dice cuál y quién administra puede agendarla igual.
    $this->service->forceFill(['access' => 'restricted', 'access_rule' => ['tags' => ['Plan de soporte'], 'segments' => []]])->save();
    $later = ['start' => $this->at->addHours(1)->utc()->toIso8601ZuluString()] + $this->body;
    $this->actingAs($this->marketing)->postJson($url, $later)->assertUnprocessable()->assertJsonPath('reason', 'restricted')->assertJsonPath('message', 'Ana no tiene la etiqueta «Plan de soporte».');
    $this->actingAs($this->owner)->postJson($url, $later + ['skip_rule' => true])->assertCreated()->assertJsonPath('hold.status', 'held');
    expect(paidAudits($this, 'appointment.rule_skipped'))->toHaveCount(1);
});

it('si la pasarela no responde o alguien más está agendando, se dice y no queda nada a medias', function () {
    $this->mp->down = true;
    $this->actingAs($this->marketing)->postJson("{$this->base}/appointments", $this->body)->assertUnprocessable()->assertJsonValidationErrorFor('payment');
    expect(bookingIn($this->ws, fn () => BookingHold::query()->live()->count()))->toBe(0);
    // Quien puede arreglarlo se entera una vez, con el motivo y dónde, sin datos de la persona.
    $this->actingAs($this->marketing)->postJson("{$this->base}/appointments", $this->body)->assertUnprocessable();
    $notices = array_values(array_filter(($this->notices)(), fn (array $n) => $n['kind'] === 'connection.alert'));
    expect($notices)->toHaveCount(2)->and($notices[0]['dedupe'])->toBe($notices[1]['dedupe'])
        ->and($notices[0])->toMatchArray(['group' => 'connections', 'title' => 'No pudimos crear el enlace de pago de «Soporte por horas»', 'path' => 'conexiones', 'contactId' => null, 'excludeUserId' => $this->marketing->id,
            'body' => 'Mercado Pago no respondió. Inténtalo en unos minutos; si sigue igual, revisa tu cuenta en Conexiones → Cobros.']);
    $this->mp->down = false;
    $this->actingAs($this->marketing)->postJson("{$this->base}/appointments", $this->body)->assertCreated();
});

it('reenviar, soltar y poner hora: el rol agente solo con sus personas y sin pedir el plan', function () {
    $held = paidBook($this, $this->ana, $this->at);
    $url = "{$this->base}/holds/{$held->hold->publicId()}";
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->postJson("$url/release")->assertNotFound();
    $this->actingAs($agent)->getJson("{$this->base}/appointments?from=2027-01-04&to=2027-01-11")->assertOk()->assertJsonPath('holds', [])->assertJsonPath('counts.held', 0);
    // Otro negocio no la encuentra.
    $other = $this->workspaceFor($other = $this->userWith2fa());
    $this->actingAs($this->owner)->postJson("/api/w/{$other->publicId()}/bookings/holds/{$held->hold->publicId()}/release")->assertStatus(404);

    $this->actingAs($this->marketing)->postJson("$url/resend")->assertOk()->assertJsonPath('sent_via', 'email');
    expect(paidMails($this))->toHaveCount(2);

    $this->actingAs($this->marketing)->postJson("$url/release")->assertOk()->assertJsonPath('hold.status', 'released')->assertJsonPath('hold.payment_url', null);
    $this->actingAs($this->marketing)->postJson("$url/release")->assertOk();
    $this->actingAs($this->marketing)->postJson("$url/resend")->assertUnprocessable();
    expect(paidAudits($this, 'booking_hold.released'))->toHaveCount(1)->and($this->mp->closed())->toBe([$held->link->external_id]);

    // El pago llegó de todos modos, con la hora ocupada: se le pone otra sin cobrar.
    bookingIn($this->ws, fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'service_id' => $this->service->id, 'starts_at' => $this->at->utc(),
        'ends_at' => $this->at->utc()->addHour(), 'status' => 'booked', 'channel' => 'manual', 'manage_token' => str_repeat('a', 40)]));
    paidPay($this, $held->link);
    $this->actingAs($this->marketing)->getJson("{$this->base}/appointments?payment=unplaced")->assertJsonPath('holds.0.status', 'unplaced')->assertJsonPath('counts.unplaced', 1);
    $this->actingAs($this->marketing)->postJson("$url/place", ['start' => $this->at->utc()->toIso8601ZuluString()])->assertUnprocessable()->assertJsonValidationErrorFor('start');
    $made = $this->actingAs($this->marketing)->postJson("$url/place", ['start' => $this->at->addHour()->utc()->toIso8601ZuluString()])->assertCreated()->assertJsonPath('payment_status', 'paid')->json();
    $this->actingAs($this->marketing)->postJson("$url/place", ['start' => $this->at->addHours(2)->utc()->toIso8601ZuluString()])->assertUnprocessable()->assertJsonPath('errors.status.0', 'Ese pago ya tiene su cita.');
    expect($made['id'])->toBe('ap_'.$held->hold->id)->and($this->mp->created())->toBe(1);
});

it('cancela el cliente: con la anticipación se le devuelve, con menos no, y se le dice', function () {
    $early = ($this->paid)();
    $cancel = fn (Appointment $a, string $by, ?bool $refund = null) => bookingIn($this->ws, fn () => app(ChangeAppointment::class)->cancel($this->ws, $a, $by, refund: $refund));
    $this->service->forceFill(['refund_hours' => 24])->save();
    expect($cancel($early, 'contact')->payment_status)->toBe('refund_due')->and(paidAudits($this, 'appointment.refund_due'))->toHaveCount(1);
    $mail = last($this->mailer->dispatched);
    expect($mail->context['text'])->toContain('Te devolvemos $80.000')->toContain('el equipo te confirma cuando salga');

    $late = ($this->paid)(CarbonImmutable::parse('2027-01-04 16:00', 'America/Bogota'), '9002');
    expect($cancel($late, 'contact')->payment_status)->toBe('paid')->and(last($this->mailer->dispatched)->context['text'])->toContain('Como faltaban menos de 24 horas, el pago no se devuelve.');

    // Sin devolución configurada, nunca.
    $this->service->forceFill(['refund_hours' => null])->save();
    $never = ($this->paid)($this->at->addDays(6), '9003');
    expect($cancel($never, 'contact')->payment_status)->toBe('paid')->and(last($this->mailer->dispatched)->context['text'])->toContain('El pago no se devuelve.');
});

it('cancela el negocio: devuelve salvo que diga que no, y «Ya la devolví» es de quien administra', function () {
    $first = ($this->paid)();
    $this->actingAs($this->marketing)->postJson("{$this->base}/appointments/{$first->publicId()}/refunded")->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->base}/appointments/{$first->publicId()}/refunded")->assertUnprocessable()->assertJsonPath('errors.status.0', 'Primero cancela la cita.');
    $this->actingAs($this->marketing)->postJson("{$this->base}/appointments/{$first->publicId()}/cancel")->assertOk()->assertJsonPath('payment_status', 'refund_due');
    $this->actingAs($this->owner)->getJson("{$this->base}/appointments?payment=refund_due")->assertJsonPath('data.0.id', $first->publicId())->assertJsonPath('counts.refund_due', 1);
    // El aviso al equipo dice qué pago devolver.
    $job = new NotifyAppointmentTeam($this->ws->id, $first->id, 'cancelled', 'staff');
    expect(bookingIn($this->ws, fn () => $job::notice($this->ws, $first->refresh(), 'cancelled', 'staff', null)->body))->toContain('Devuélvele $80.000')->toContain('pago 9001');

    $this->actingAs($this->owner)->postJson("{$this->base}/appointments/{$first->publicId()}/refunded")->assertOk()->assertJsonPath('payment_status', 'refunded');
    $this->actingAs($this->owner)->postJson("{$this->base}/appointments/{$first->publicId()}/refunded")->assertUnprocessable();
    expect(paidAudits($this, 'appointment.refunded'))->toHaveCount(1)->and(($this->money)()['store_total'])->toBe('0.00');

    $second = ($this->paid)($this->at->addDay(), '9002');
    $this->actingAs($this->marketing)->postJson("{$this->base}/appointments/{$second->publicId()}/cancel", ['refund' => false])->assertOk()->assertJsonPath('payment_status', 'paid');
});

it('la pasarela avisa la devolución: una cita futura se cancela sola, una que ya pasó solo cambia su pago', function () {
    $future = ($this->paid)();
    paidPay($this, bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($future->payment_link_id)), '9001', ['status' => 'refunded']);
    expect($future->refresh()->only(['status', 'payment_status']))->toBe(['status' => 'cancelled', 'payment_status' => 'refunded'])
        ->and(last($this->mailer->dispatched)->context['text'])->toContain('Te devolvimos $80.000');
    $event = $this->chRows($this->ws, "SELECT toString(properties.reason) AS reason FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'appointment.cancelled'");
    expect(array_column($event, 'reason'))->toBe(['refunded']);

    $past = ($this->paid)($this->at, '9002');
    $this->travelTo($this->at->addHours(3));
    bookingIn($this->ws, fn () => $past->forceFill(['status' => 'completed'])->save());
    paidPay($this, bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($past->payment_link_id)), '9002', ['status' => 'charged_back']);
    expect($past->refresh()->only(['status', 'payment_status']))->toBe(['status' => 'completed', 'payment_status' => 'refunded']);
});

it('devolver un pago que se quedó sin hora lo cierra y no se puede usar después', function () {
    $held = paidBook($this, $this->ana, $this->at);
    $this->travelTo($this->at->addHour());
    paidPay($this, $held->link);
    expect(paidHoldOf($this, $held->hold->id)->status)->toBe('unplaced');
    $url = "{$this->base}/holds/{$held->hold->publicId()}";
    $this->actingAs($this->marketing)->postJson("$url/refunded")->assertForbidden();
    $this->actingAs($this->owner)->postJson("$url/refunded")->assertOk()->assertJsonPath('hold.status', 'refunded');
    $this->actingAs($this->owner)->postJson("$url/refunded")->assertUnprocessable();
    $this->actingAs($this->owner)->postJson("$url/place", ['start' => $this->at->addDay()->utc()->toIso8601ZuluString()])->assertUnprocessable();
    expect(paidAppointments($this))->toBe([])->and(($this->money)()['store_total'])->toBe('0.00');
});

it('mover una cita pagada no cobra otra vez y conserva su pago', function () {
    $a = ($this->paid)();
    $this->actingAs($this->marketing)->postJson("{$this->base}/appointments/{$a->publicId()}/reschedule", ['start' => $this->at->addDay()->utc()->toIso8601ZuluString()])
        ->assertOk()->assertJsonPath('payment_status', 'paid')->assertJsonPath('status', 'confirmed');
    expect($this->mp->created())->toBe(1)->and($a->refresh()->payment_link_id)->not->toBeNull();
});

it('una cita pagada nace confirmada: sale lo de siempre una sola vez y nadie le pide confirmar', function () {
    $a = ($this->paid)();
    expect($a->status)->toBe('confirmed');
    $events = fn (string $name) => $this->chRows($this->ws, "SELECT event FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = '{$name}'");
    expect($events('appointment.booked'))->toHaveCount(1)->and($events('appointment.confirmed'))->toBe([])
        ->and(bookingIn($this->ws, fn () => Notice::query()->where('user_id', $this->owner->id)->where('kind', 'like', 'appointment.%')->pluck('title')->all()))->toBe(['Nueva cita: Soporte por horas']);
    Queue::assertPushed(SyncAppointmentCalendar::class, 1);

    // Por un WhatsApp sin plantillas, el recordatorio de una sin pagar pide confirmarla; el de esta, no.
    $free = bookingIn($this->ws, function () {
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active', 'is_default' => true]);

        return Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'service_id' => $this->service->id, 'starts_at' => $this->at->addHour()->utc(),
            'ends_at' => $this->at->addHours(2)->utc(), 'status' => 'booked', 'channel' => 'manual', 'manage_token' => str_repeat('b', 40)]);
    });
    $this->travelTo($this->at->subHours(23));
    $this->artisan('igr:bookings:tick')->assertSuccessful();
    $texts = collect($this->mailer->dispatched)->filter(fn ($m) => str_contains((string) $m->idempotencyKey, ':reminder_'))->mapWithKeys(fn ($m) => [$m->sourceId => $m->context['text']]);
    expect($texts[$a->publicId()])->toContain('Te recordamos tu cita')->toContain('Responde «Reprogramar»')->not->toContain('Confirmo')
        ->and($texts[$free->publicId()])->toContain('Responde «Confirmo»');

    // La mueve ella misma desde su enlace: sigue confirmada.
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->reschedule($this->ws, $a->refresh(), $this->at->addDay(), 'contact'));
    expect($a->refresh()->status)->toBe('confirmed');
    // Una que nadie pagó vuelve a «Pendiente», como siempre.
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->reschedule($this->ws, $free->refresh(), $this->at->addDays(2), 'contact'));
    expect($free->refresh()->status)->toBe('rescheduled');
});

it('la venta se cuenta una vez: el lead de la cita se gana y un pago repetido no suma', function () {
    $chat = paidChat($this, $this->ana);
    $held = paidBook($this, $this->ana, $this->at, ['conversation' => $chat]);
    paidPay($this, $held->link);
    $lead = bookingIn($this->ws, fn () => Lead::query()->sole());
    expect($lead->won_at)->not->toBeNull()->and((float) $lead->value_ws)->toBe(80000.0)->and($held->link->refresh()->counts_in)->toBe('lead');
    $money = ($this->money)();
    expect($money['store_total'])->toBe('80000.00')->and(collect($money['modules'])->pluck('revenue', 'key')->all())->toMatchArray(['bookings' => '80000.00']);
    // La apartó el agente en el chat: la vendió la IA.
    $chats = app(MoneyGenerated::class)->fromConversations($this->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay());
    expect($chats['ai'])->toBe(['revenue' => '80000.00', 'orders' => 1])->and($chats['team']['orders'])->toBe(0);

    paidPay($this, $held->link, '9002');
    expect(($this->money)()['store_total'])->toBe('80000.00')->and(paidAudits($this, 'payments.duplicate'))->toHaveCount(1)
        ->and(collect(($this->notices)())->pluck('body')->filter(fn ($b) => str_contains((string) $b, '9002'))->count())->toBe(1);
});

it('si paga dos enlaces de la misma cita casi a la vez, solo uno queda como venta', function () {
    $first = paidBook($this, $this->ana, $this->at);
    $this->travel(25)->minutes();
    $second = paidBook($this, $this->ana, $this->at->addHour());
    // Los dos pagos se registran antes de que la agenda confirme el primero.
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class, ConfirmPaidHold::class]);
    paidPay($this, $first->link);
    paidPay($this, $second->link, '9002');
    $lead = bookingIn($this->ws, fn () => Lead::query()->sole());
    expect((float) $lead->value_ws)->toBe(160000.0);

    foreach ([$first, $second] as $held) {
        bookingIn($this->ws, fn () => app()->call([new ConfirmPaidHold($this->ws->id, $held->link->id), 'handle']));
    }
    expect(paidAppointments($this))->toHaveCount(1)->and((float) $lead->fresh()->value_ws)->toBe(80000.0)
        ->and([$first->link->refresh()->counts_in, $second->link->refresh()->counts_in])->toBe(['lead', null])
        ->and(($this->money)()['store_total'])->toBe('80000.00')->and(paidAudits($this, 'payments.duplicate'))->toHaveCount(1);
});

it('quien ya tenía un lead abierto lo conserva: el pago de la cita cuenta aparte, del equipo si la inició un asesor', function () {
    bookingIn($this->ws, fn () => app(LeadIntake::class)->capture(new LeadIntakeInput(workspaceId: $this->ws->id, contactId: $this->ana->id, origin: 'whatsapp', originRef: 'cnv_1', service: 'Página web nueva', value: '3500000')));
    $chat = paidChat($this, $this->ana);
    $held = paidBook($this, $this->ana, $this->at, ['identity' => 'team', 'channel' => 'inbox', 'conversation' => $chat, 'userId' => $this->marketing->id]);
    paidPay($this, $held->link);

    $lead = bookingIn($this->ws, fn () => Lead::query()->sole());
    expect($lead->won_at)->toBeNull()->and((float) $lead->value_ws)->toBe(3500000.0)->and($held->link->refresh()->only(['counts_in', 'lead_id']))->toBe(['counts_in' => 'charge', 'lead_id' => null]);
    $chats = app(MoneyGenerated::class)->fromConversations($this->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay());
    expect(($this->money)()['store_total'])->toBe('80000.00')->and($chats['team'])->toBe(['revenue' => '80000.00', 'orders' => 1])
        ->and(collect(($this->money)()['modules'])->firstWhere('key', 'bookings')['revenue'])->toBe('80000.00');
});

it('una hora que no se pagó deja el lead abierto con su nota y no aparece como cita, venta ni cliente ganado', function () {
    $held = paidBook($this, $this->ana, $this->at);
    expect($this->chRows($this->ws, "SELECT event FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'appointment.booked'"))->toBe([]);
    $this->travel(36)->minutes();
    paidMinute($this);
    [$lead, $notes] = bookingIn($this->ws, fn () => [Lead::query()->sole(), LeadActivity::query()->where('kind', 'note')->get()->map(fn ($a) => decrypt($a->data['body']))->all()]);
    expect($lead->won_at)->toBeNull()->and($notes)->toBe(['Apartó una hora y no pagó.'])->and(($this->money)()['store_total'])->toBe('0.00')
        ->and(paidHoldOf($this, $held->hold->id)->status)->toBe('expired')->and(DB::table('appointments')->count())->toBe(0);
});

it('la cita pagada sale con lo que valía en el evento y el equipo se entera de que ya pagó', function () {
    $a = ($this->paid)();
    $event = $this->chRows($this->ws, "SELECT toString(properties.paid) AS paid, toString(properties.price) AS price, toString(properties.currency) AS currency FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'appointment.booked'");
    expect($event)->toHaveCount(1)->and($event[0]['price'])->toBe('80000.00')->and($event[0]['currency'])->toBe('COP')->and($event[0]['paid'])->toBe('true')
        ->and(bookingIn($this->ws, fn () => NotifyAppointmentTeam::notice($this->ws, $a, 'booked', 'system', null)->body))->toContain('Pagó $80.000')
        ->and(collect($this->mailer->dispatched)->last()->context['text'])->toContain('Recibimos tu pago de $80.000');
});

it('el resumen dice cuántas pagaron, cuánto entró y cuántas no pagaron; el dinero, solo a quien ve los tableros', function () {
    $a = ($this->paid)();
    ($this->paid)($this->at->addDay(), '9002');
    // Una que no se pagó y una que la persona cambió por otra hora: solo la primera cuenta.
    $luis = bookingContact($this->ws, ['first_name' => 'Luis', 'last_name' => 'Mora', 'email' => 'luis@example.com', 'phone' => '+573007654321']);
    paidBook($this, $luis, $this->at->addHour());
    bookingHold($this->ws, $luis, $this->service, ['status' => 'released', 'end_reason' => 'replaced']);
    bookingHold($this->ws, $luis, $this->service, ['status' => 'released', 'end_reason' => 'link_failed']);
    $this->travel(40)->minutes();
    paidMinute($this);

    $this->actingAs($this->owner)->getJson("{$this->base}/metrics")->assertOk()->assertJsonPath('payments', ['paid' => 2, 'collected' => '160000.00', 'due' => '0.00', 'currency' => 'COP', 'unpaid' => 1]);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson("{$this->base}/metrics")->assertOk()->assertJsonPath('payments.paid', 2)->assertJsonPath('payments.collected', null);
    // Lo que se devolvió deja de sumar.
    $this->actingAs($this->owner)->postJson("{$this->base}/appointments/{$a->publicId()}/cancel")->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->base}/appointments/{$a->publicId()}/refunded")->assertOk();
    $this->getJson("{$this->base}/metrics")->assertOk()->assertJsonPath('payments.paid', 1)->assertJsonPath('payments.collected', '80000.00');
});
