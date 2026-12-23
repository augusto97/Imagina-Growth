<?php

use App\Domain\Bookings\Actions\ScheduleAppointment;
use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Chat\ChatBookingReply;
use App\Domain\Bookings\Contracts\BookingChatMessages;
use App\Domain\Bookings\Data\BookingRequest;
use App\Domain\Bookings\Exceptions\BookingNotAllowed;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/BookingFixtures.php';

/*
 * La base de las citas con reglas y pago (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6 y §10): la página, el panel y
 * el chat agendan por la misma puerta y, sin reglas, todo sigue como antes.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class]);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    [$this->site] = $this->connectedSite($this->ws);
    FakeMessageDispatcher::install();
    $this->leads = bookingFakeLeads();
    $this->service = bookingService($this->ws);
    bookingHours($this->ws);
    $this->contact = bookingContact($this->ws);
    $this->at = CarbonImmutable::parse('2026-11-30 10:00', 'America/Bogota');
    $this->book = fn (array $more = []) => bookingIn($this->ws, fn () => app(ScheduleAppointment::class)->handle($this->ws, $this->service, $this->at, $this->contact,
        new BookingRequest(...$more + ['identity' => 'chat', 'channel' => 'agent'])));
});

/** Unas reglas que anotan qué se les preguntó y, si se pide, dicen que no. */
function bookingSpyRules(?string $deny = null): object
{
    $spy = new class($deny) extends BookingRules
    {
        /** @var list<array{0: string|null, 1: string, 2: string|null}> */
        public array $asked = [];

        public function __construct(private readonly ?string $deny) {}

        public function decide(Workspace $ws, BookingService $service, ?Contact $contact, string $identity, ?string $place = null): BookingDecision
        {
            $this->asked[] = [$contact?->id, $identity, $place];

            return $this->deny !== null ? new BookingDecision(allowed: false, reason: $this->deny) : parent::decide($ws, $service, $contact, $identity, $place);
        }
    };
    app()->instance(BookingRules::class, $spy);

    return $spy;
}

it('un servicio de antes queda abierto, en la página y en el chat, sin pago', function () {
    // Como lo dejó la versión anterior: sin las columnas nuevas.
    $id = strtoupper((string) Str::ulid());
    DB::table('booking_services')->insert(['id' => $id, 'workspace_id' => $this->ws->id, 'name' => 'Asesoría', 'slug' => 'asesoria', 'duration_min' => 30, 'active' => true]);
    bookingIn($this->ws, function () use ($id) {
        $old = BookingService::query()->findOrFail($id);
        $rules = ['access', 'access_rule', 'on_page', 'on_chat', 'offer_when', 'max_per_contact', 'max_per_contact_days', 'payment_mode', 'hold_minutes', 'free_rule', 'payment_account_id', 'refund_hours'];
        expect($old->only($rules))->toBe(['access' => 'public', 'access_rule' => null, 'on_page' => true, 'on_chat' => true, 'offer_when' => null, 'max_per_contact' => null,
            'max_per_contact_days' => null, 'payment_mode' => 'none', 'hold_minutes' => 30, 'free_rule' => null, 'payment_account_id' => null, 'refund_hours' => 24]);
        // Uno recién creado trae lo mismo sin volver a leerlo.
        $new = BookingService::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Nueva', 'slug' => 'nueva', 'duration_min' => 30]);
        expect($new->only(['access', 'on_page', 'on_chat', 'payment_mode', 'hold_minutes', 'refund_hours']))
            ->toBe(['access' => 'public', 'on_page' => true, 'on_chat' => true, 'payment_mode' => 'none', 'hold_minutes' => 30, 'refund_hours' => 24]);
    });
});

it('sin reglas todo se ofrece y nada se paga', function () {
    bookingService($this->ws, ['name' => 'Apagado', 'slug' => 'apagado', 'active' => false]);
    bookingService($this->ws, ['name' => 'Asesoría', 'slug' => 'asesoria']);
    bookingService($this->workspaceFor($this->userWith2fa(), 'Otro negocio'), ['name' => 'De otro negocio', 'slug' => 'ajeno']);
    $offered = bookingIn($this->ws, fn () => app(BookingRules::class)->offered($this->ws, null, 'typed', 'page'));

    expect(array_map(fn (array $o) => $o['service']->name, $offered))->toBe(['Asesoría', 'Valoración inicial']);
    foreach ($offered as $o) {
        expect($o['decision'])->toEqual(new BookingDecision(allowed: true, reason: null, payment: 'none', amount: null, currency: null, holdMinutes: 30, because: null));
    }
});

it('agenda la cita con lo que trae el pedido y dice que quedó agendada', function () {
    $outcome = ($this->book)(['notes' => 'Trae exámenes', 'answers' => [['id' => 'qabc', 'label' => '¿Edad?', 'value' => '32']], 'source' => ['channel' => 'whatsapp'], 'siteId' => $this->site->id]);

    expect($outcome->kind)->toBe('booked')->and($outcome->hold)->toBeNull()->and($outcome->link)->toBeNull()
        ->and($outcome->manageToken())->toBe($outcome->appointment->manage_token);
    $a = bookingIn($this->ws, fn () => Appointment::query()->sole());
    expect($a->id)->toBe($outcome->appointment->id)->and($a->contact_id)->toBe($this->contact->id)->and($a->channel)->toBe('agent')
        ->and($a->notes)->toBe('Trae exámenes')->and($a->answers[0]['value'])->toBe('32')->and($a->payment_status)->toBeNull()
        ->and($this->leads->captured[0]->source)->toBe(['channel' => 'whatsapp'])->and($this->leads->captured[0]->siteId)->toBe($this->site->id);

    // La misma persona a la misma hora es la misma cita (0.84.0); para otra persona, esa hora ya no está.
    expect(($this->book)()->appointment->id)->toBe($a->id)->and($this->leads->captured)->toHaveCount(1);
    $this->contact = bookingContact($this->ws, ['first_name' => 'Luis', 'email' => 'luis@example.com', 'phone' => '+573007654321']);
    expect(fn () => ($this->book)())->toThrow(SlotTaken::class);
});

it('los horarios del equipo y «Otra hora» los pide quien agenda, no la identidad', function () {
    $this->at = CarbonImmutable::parse('2026-11-30 08:00', 'America/Bogota');  // antes de abrir y con menos de 2 h de anticipación
    expect(fn () => ($this->book)(['identity' => 'team']))->toThrow(SlotTaken::class)
        ->and(fn () => ($this->book)(['identity' => 'team', 'channel' => 'manual', 'teamSlots' => true]))->toThrow(SlotTaken::class)
        ->and(($this->book)(['identity' => 'team', 'channel' => 'manual', 'teamSlots' => true, 'otherTime' => true])->kind)->toBe('booked');
});

it('si la regla dice que no, no agenda nada', function () {
    bookingSpyRules('restricted');
    try {
        ($this->book)();
        $this->fail('Agendó sin permiso.');
    } catch (BookingNotAllowed $e) {
        expect($e->decision->reason)->toBe('restricted');
    }
    expect(DB::table('appointments')->count())->toBe(0)->and($this->leads->captured)->toBe([]);
});

it('cada canal dice en qué lugar se agenda', function (string $identity, string $channel, string $place) {
    expect((new BookingRequest(identity: $identity, channel: $channel))->place())->toBe($place);
})->with([
    'la página' => ['typed', 'page', 'page'], 'su enlace personal' => ['link', 'page', 'link'], 'el agente' => ['chat', 'agent', 'chat'],
    'una acción del asesor' => ['team', 'inbox', 'chat'], 'el panel' => ['team', 'manual', 'panel'],
]);

it('la página, el panel y el chat le preguntan a la regla quién es y dónde está', function () {
    $spy = bookingSpyRules();
    $this->post("/p/{$this->site->public_key}/reservar/valoracion", ['start' => '2026-11-30T14:00:00Z', 'name' => 'Ana Ruiz', 'phone' => '3001234567', 't' => bookingStamp($this->ws)])->assertStatus(303);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/bookings/appointments", ['contact_id' => $this->contact->publicId(), 'service_id' => $this->service->publicId(), 'start' => '2026-11-30T15:00:00Z'])->assertCreated();
    $tap = function (string $channel, string $start): void {
        $message = bookingIn($this->ws, fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel' => $channel, 'provider' => 'x', 'direction' => 'in',
            'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'interactive', 'button_payload' => ChatBookingIds::book($this->service->id, CarbonImmutable::parse($start))]]));
        app(ChatBookingReply::class)->handle(new InboundMessageReceived($this->ws->id, $message->id, null, $this->contact->id, false));
    };
    $tap('whatsapp', '2026-11-30T16:00:00Z');
    $tap('web', '2026-12-01T14:00:00Z');

    // La página pregunta dos veces: antes de saber quién es (¿ese servicio existe para cualquiera?) y al agendar.
    expect($spy->asked[0])->toBe([null, 'typed', 'page']);
    // En el chat de la web el visitante pudo escribir el correo de otra persona: es `typed`.
    expect(array_map(fn (array $a) => [$a[1], $a[2]], array_slice($spy->asked, 1)))->toBe([['typed', 'page'], ['team', 'panel'], ['chat', 'chat'], ['typed', 'chat']])
        ->and(array_unique(array_column(array_slice($spy->asked, 2), 0)))->toBe([$this->contact->id])
        ->and(DB::table('appointments')->pluck('channel')->sort()->values()->all())->toBe(['agent', 'agent', 'manual', 'page']);
});

it('una hora apartada ocupa el horario solo hasta que se acaba el tiempo y guarda su token como una cita', function () {
    $hold = bookingHold($this->ws, $this->contact, $this->service, ['notes' => 'Es urgente']);
    $token = $hold->manage_token;
    bookingIn($this->ws, function () use ($hold, $token) {
        $fresh = BookingHold::query()->findOrFail($hold->id);
        expect($fresh->publicId())->toStartWith('hd_')->and($fresh->isLive())->toBeTrue()->and(BookingHold::query()->live()->count())->toBe(1)
            ->and($fresh->manage_token)->toBe($token)->and($fresh->manage_token_hash)->toBe(ManageToken::hash($token))
            ->and($fresh->toArray())->not->toHaveKeys(['manage_token', 'manage_token_hash', 'notes', 'answers']);
        $raw = DB::table('booking_holds')->where('id', $hold->id)->first();
        expect($raw->manage_token)->not->toContain($token)->and($raw->notes)->not->toContain('urgente');

        $this->travel(36)->minutes();
        expect($fresh->isLive())->toBeFalse()->and(BookingHold::query()->live()->count())->toBe(0);
    });
});

it('el enlace personal solo guarda su huella y deja de servir vencido o anulado', function () {
    [$link, $token] = bookingAccessLink($this->ws, $this->contact);
    expect($link->publicId())->toStartWith('bal_')->and($link->isUsable())->toBeTrue()->and($link->toArray())->not->toHaveKey('token_hash')
        ->and((array) DB::table('booking_access_links')->where('id', $link->id)->first())->not->toContain($token)
        ->and($link->forceFill(['revoked_at' => now()])->isUsable())->toBeFalse()
        ->and($link->forceFill(['revoked_at' => null, 'expires_at' => now()->subMinute()])->isUsable())->toBeFalse();
});

it('sin un chat, los mensajes de la hora apartada no salen por ahí: quien cobra manda el correo', function () {
    $hold = bookingHold($this->ws, $this->contact, $this->service);
    $messages = app(BookingChatMessages::class);
    $link = new PaymentLink;
    expect([$messages->held($this->ws, $hold, $link), $messages->reminder($this->ws, $hold, $link), $messages->extended($this->ws, $hold),
        $messages->confirmed($this->ws, $hold, new Appointment), $messages->expired($this->ws, $hold), $messages->unplaced($this->ws, $hold)])->toBe([false, false, false, false, false, false]);
});
