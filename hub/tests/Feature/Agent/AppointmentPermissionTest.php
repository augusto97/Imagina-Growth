<?php

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Packages\ManualSale;
use App\Domain\Bookings\Packages\SellPackage;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Agent\Support\TeamApprovalFixtures;

require_once __DIR__.'/../Bookings/BookingFixtures.php';

/*
 * Cancelar y mover una cita con su permiso (0.90.0, docs/diseno/conexiones-abiertas.md §5): sin tocar nada las confirma el cliente con un
 * toque, como siempre; si se eligió, las hace la IA en el momento o las autoriza el equipo. Y el enlace de un paquete, que es un cobro.
 */
uses(TeamApprovalFixtures::class);

function aptAt(string $at): CarbonImmutable
{
    return CarbonImmutable::parse($at, 'America/Bogota')->utc();
}

beforeEach(function () {
    // Lunes 4 de enero de 2027, 8:00 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2027-01-04 08:00:00', 'America/Bogota'));
    $this->setUpTeamApprovals();
    Queue::fake([SyncAppointmentCalendar::class]);
    bookingHours($this->ws, start: '09:00', end: '17:00');
    $this->service = bookingService($this->ws, ['name' => 'Limpieza dental', 'slug' => 'limpieza']);
    $this->appointment = ($this->in)(fn (): Appointment => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $this->service->id,
        'starts_at' => aptAt('2027-01-07 15:00'), 'ends_at' => aptAt('2027-01-07 16:00'), 'status' => 'booked', 'channel' => 'agent', 'manage_token' => ManageToken::generate()]));
    $this->now = fn (): Appointment => ($this->in)(fn () => Appointment::query()->findOrFail($this->appointment->id));
    $this->when = fn (): string => ($this->now)()->starts_at->setTimezone('America/Bogota')->format('Y-m-d H:i');
    $this->permit = fn (array $modes) => ($this->in)(fn () => AgentSettings::query()->sole()->forceFill(['permissions' => $modes])->save());
    $this->cancels = function (string $reply, bool $knows = false, string $says = 'Quiero cancelar mi cita del jueves'): FakeAiGateway {
        $ai = FakeAiGateway::install()->callTool('cancel_appointment', ['appointment_id' => $this->appointment->publicId(), 'customer_knows' => $knows])->reply($reply);
        $this->says($says);

        return $ai;
    };
    $this->moves = function (string $reply, ?string $date = '2027-01-08', ?string $time = '10:00', string $says = '¿Me la pasas para el viernes a las 10?'): FakeAiGateway {
        $ai = FakeAiGateway::install()->callTool('reschedule_appointment', ['appointment_id' => $this->appointment->publicId(), 'date' => $date, 'part_of_day' => null, 'time' => $time])->reply($reply);
        $this->says($says);

        return $ai;
    };
    $this->taken = fn (string $at) => ($this->in)(fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $this->service->id, 'starts_at' => aptAt($at),
        'ends_at' => aptAt($at)->addHour(), 'status' => 'booked', 'channel' => 'page', 'manage_token' => ManageToken::generate()]));
    $this->paid = function (array $service = ['refund_hours' => 24]): void {
        ($this->in)(function () use ($service): void {
            $this->service->forceFill($service)->save();
            $this->appointment->forceFill(['payment_status' => 'paid', 'price' => '80000', 'currency' => 'COP'])->save();
        });
    };
    $this->asked = fn (): int => ($this->in)(fn () => TeamQuestion::query()->count());
});

it('sin tocar nada, el cliente la cancela y la mueve con un toque, como siempre', function () {
    $ai = ($this->cancels)('¿Confirmas que cancelamos tu cita?');
    expect(($this->now)()->status)->toBe('booked')->and(array_column(array_column(end($this->graph)['interactive']['action']['buttons'], 'reply'), 'id'))->toContain(ChatBookingIds::cancel($this->appointment->id))
        ->and($ai->requests[0]['tools'])->toContain('cancel_appointment', 'reschedule_appointment')->and($ai->requests[0]['request']->system)->not->toContain('autoriza una persona');
    $this->taps(ChatBookingIds::reschedule($this->appointment->id, aptAt('2027-01-08 10:00')));
    expect(($this->when)())->toBe('2027-01-08 10:00')->and(last($this->received()))->toStartWith('¡Listo! Movimos tu cita.');
    $this->taps(ChatBookingIds::cancel($this->appointment->id));
    expect(($this->now)()->status)->toBe('cancelled')->and(($this->asked)())->toBe(0)->and($this->runs())->toBe([]);
});

it('si la autoriza el equipo, pide cancelarla y al hacerlo queda cancelada', function () {
    ($this->permit)(['cancel_appointment' => 'team']);
    ($this->cancels)('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $q = $this->question();
    expect(($this->now)()->status)->toBe('booked')->and($q->proposal['name'])->toBe('Cancelar una cita')
        ->and(array_column($q->proposal['fields'], 'text', 'label'))->toBe(['Servicio' => 'Limpieza dental', 'Cita' => 'jueves 7 de enero a las 3:00 pm']);
    $ai = FakeAiGateway::install()->reply('Listo, tu cita del jueves quedó cancelada.');
    $this->allow($q)->assertOk();
    expect(($this->now)()->status)->toBe('cancelled')->and(last($this->received()))->toBe('Listo, tu cita del jueves quedó cancelada.')
        ->and(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('Limpieza dental');
});

it('si pagó, primero sabe qué pasa con eso; lo que se le dijo se respeta aunque el equipo conteste tarde', function () {
    ($this->paid)();
    ($this->permit)(['cancel_appointment' => 'team']);
    ($this->cancels)('Si la cancelas te devolvemos $80.000. ¿La cancelo?');
    expect(($this->asked)())->toBe(0)->and($this->told())->toContain('Te devolvemos $80.000.')->toContain('needs_ok');
    ($this->cancels)('Déjame confirmarlo con el equipo y te cuento por aquí.', true, 'Sí, cancélala');
    $q = $this->question();
    expect(array_column($q->proposal['fields'], 'text', 'label')['Lo que pagó'])->toBe('Se le devuelve: $80.000');
    // La autorizan cuando ya faltan menos de 24 horas: lo que cuenta es cuándo lo pidió.
    ($this->in)(fn () => $q->forceFill(['due_at' => aptAt('2027-01-08 09:00')])->save());
    $this->travelTo(CarbonImmutable::parse('2027-01-07 10:00', 'America/Bogota'));
    FakeAiGateway::install()->reply('Listo, tu cita quedó cancelada y te devolvemos $80.000.');
    $this->allow($q)->assertOk();
    expect(($this->now)()->status)->toBe('cancelled')->and(($this->now)()->payment_status)->toBe('refund_due');
});

it('si la usa sola, la cancela en el momento, también si pagó y ya sabe qué pasa con eso', function () {
    ($this->paid)(['refund_hours' => null]);
    ($this->permit)(['cancel_appointment' => 'alone']);
    ($this->cancels)('El pago no se devuelve. ¿Aun así la cancelo?');
    expect(($this->now)()->status)->toBe('booked');
    ($this->cancels)('Listo, tu cita del jueves quedó cancelada. El pago no se devuelve.', true, 'Sí');
    expect(($this->now)()->status)->toBe('cancelled')->and(($this->now)()->payment_status)->toBe('paid')->and(($this->asked)())->toBe(0)
        ->and($this->runs()[0]->status)->toBe('succeeded')->and($this->runs()[0]->action_key)->toBe('own:cancel_appointment')->and($this->runs()[0]->decided_by)->toBeNull();
});

it('el botón de un mensaje de antes también respeta el permiso de ahora', function () {
    ($this->cancels)('¿Confirmas que cancelamos tu cita?');
    ($this->permit)(['cancel_appointment' => 'team']);
    $this->taps(ChatBookingIds::cancel($this->appointment->id));
    $q = $this->question();
    expect(($this->now)()->status)->toBe('booked')->and(last($this->received()))->toStartWith('Le pedí al equipo cancelar tu cita de Limpieza dental del jueves 7 de enero a las 3:00 pm.')
        ->and($q->isApproval())->toBeTrue();
    // Otro toque no abre otra petición.
    $this->taps(ChatBookingIds::cancel($this->appointment->id));
    expect(($this->asked)())->toBe(1)->and(last($this->received()))->toStartWith('Ya se lo pedí al equipo.');
    $seen = $this->allow($q)->assertStatus(409)->assertJsonPath('error', 'wrote')->json('seen');
    FakeAiGateway::install()->reply('Listo, tu cita quedó cancelada.');
    $this->allow($q, ['seen' => $seen])->assertOk();
    expect(($this->now)()->status)->toBe('cancelled');
});

it('si se arrepiente con el botón, nadie la cancela después', function () {
    ($this->cancels)('¿Confirmas que cancelamos tu cita?');
    ($this->permit)(['cancel_appointment' => 'team']);
    $this->taps(ChatBookingIds::cancel($this->appointment->id));
    $q = $this->question();
    $this->taps(ChatBookingIds::keep($this->appointment->id));
    expect(last($this->received()))->toStartWith('Perfecto, tu cita sigue en pie.')->and($this->fresh($q)->status)->toBe('canceled');
    $this->allow($q)->assertStatus(409);
    expect(($this->now)()->status)->toBe('booked');
    $event = ($this->in)(fn () => ConversationEvent::query()->where('kind', 'team_question_withdrawn')->sole());
    expect($event->actor)->toBe('contact');
});

it('apagada, la IA no la tiene y un botón de antes le pasa el chat a una persona', function () {
    ($this->permit)(['cancel_appointment' => 'off', 'reschedule_appointment' => 'off']);
    $ai = FakeAiGateway::install()->reply('Eso te lo ayuda a cambiar una persona del equipo.');
    $this->says('Quiero cancelar mi cita');
    expect($ai->requests[0]['tools'])->toContain('my_appointments', 'offer_appointment_slots')->not->toContain('cancel_appointment')->not->toContain('reschedule_appointment');
    $this->taps(ChatBookingIds::cancel($this->appointment->id));
    expect(($this->now)()->status)->toBe('booked')->and(last($this->received()))->toBe('Una persona del equipo te ayuda con tu cita en breve.')->and($this->chat()->ai_mode)->toBe('off');
});

it('si la cita cambió mientras decidían, lo dice y no la cancela', function (Closure $change, string $why) {
    ($this->permit)(['cancel_appointment' => 'team']);
    ($this->cancels)('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $q = $this->question();
    $change->call($this);
    ($this->in)(fn () => TeamQuestion::query()->update(['due_at' => now()->addHour()]));
    FakeAiGateway::install();
    expect($this->allow($q)->assertStatus(409)->json('message'))->toContain($why)->and(($this->now)()->status)->not->toBe('completed');
})->with([
    'la movieron' => [fn () => ($this->in)(fn () => $this->appointment->forceFill(['starts_at' => aptAt('2027-01-11 09:00'), 'ends_at' => aptAt('2027-01-11 10:00')])->save()), 'ahora es el lunes 11 de enero a las 9:00 am'],
    'ya la cancelaron' => [fn () => ($this->in)(fn () => $this->appointment->forceFill(['status' => 'cancelled'])->save()), 'ya está cancelada'],
    'ya pasó' => [fn () => $this->travelTo(CarbonImmutable::parse('2027-01-07 18:00', 'America/Bogota')), 'ya pasó'],
    'la pagó' => [fn () => ($this->paid)(), 'Cancélala desde Agenda'],
]);

it('pide mover la cita a la hora que dijo y al hacerlo queda a esa hora', function () {
    ($this->permit)(['reschedule_appointment' => 'team']);
    ($this->moves)('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $q = $this->question();
    expect(($this->when)())->toBe('2027-01-07 15:00')->and(array_column($q->proposal['fields'], 'text', 'label'))->toBe(['Servicio' => 'Limpieza dental',
        'Cita de ahora' => 'jueves 7 de enero a las 3:00 pm', 'Nueva hora' => 'viernes 8 de enero a las 10:00 am']);
    FakeAiGateway::install()->reply('¡Listo! Tu cita quedó para el viernes 8 de enero a las 10:00 am.');
    $this->allow($q)->assertOk();
    expect(($this->when)())->toBe('2027-01-08 10:00')->and(last($this->received()))->toContain('viernes 8 de enero');
});

it('si la hora se ocupó, dice cuáles quedan y «Cambiar algo» la mueve a otra que esté libre', function () {
    ($this->permit)(['reschedule_appointment' => 'team']);
    ($this->moves)('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $q = $this->question();
    ($this->taken)('2027-01-08 10:00');
    FakeAiGateway::install();
    expect($this->allow($q)->assertStatus(409)->json('message'))->toContain('Esa hora ya se ocupó. Ese día quedan:')->and(($this->when)())->toBe('2027-01-07 15:00');
    $this->allow($q, ['changes' => ['to' => '2027-01-08T10:00']])->assertStatus(422)->assertJsonPath('field', 'to');
    $this->allow($q, ['changes' => ['to' => '2027-01-03T10:00']])->assertStatus(422)->assertJsonPath('message', 'Esa hora ya pasó. Elige otra.');
    $this->allow($q, ['changes' => ['to' => 'mañana']])->assertStatus(422)->assertJsonPath('message', 'Elige el día y la hora.');
    FakeAiGateway::install()->reply('¡Listo! A esa hora ya no se podía: quedó para el viernes 8 de enero a las 2:00 pm.');
    $this->allow($q, ['changes' => ['to' => '2027-01-08T14:00']])->assertOk();
    expect(($this->when)())->toBe('2027-01-08 14:00')->and($this->fresh($q)->proposal['changed'][0])->toMatchArray(['key' => 'to', 'from' => 'viernes 8 de enero a las 10:00 am', 'to' => 'viernes 8 de enero a las 2:00 pm']);
});

it('si la usa sola, la mueve en el momento cuando dijo la hora; si no, le muestra horarios y con tocar uno queda', function () {
    ($this->permit)(['reschedule_appointment' => 'alone']);
    ($this->moves)('¡Listo! Tu cita quedó para el viernes 8 de enero a las 10:00 am.');
    expect(($this->when)())->toBe('2027-01-08 10:00')->and($this->runs()[0]->status)->toBe('succeeded')->and(($this->asked)())->toBe(0);
    // Una hora que no está libre no se inventa: van las que quedan.
    ($this->taken)('2027-01-12 10:00');
    ($this->moves)('A esa hora no se puede; estos son los que quedan.', '2027-01-12', '10:00', '¿Y el martes a las 10?');
    expect(($this->when)())->toBe('2027-01-08 10:00')->and($this->told())->toContain('options');
    $this->taps(ChatBookingIds::reschedule($this->appointment->id, aptAt('2027-01-12 11:00')));
    expect(($this->when)())->toBe('2027-01-12 11:00');
});

it('con el equipo, tocar un horario lo pide y no la mueve', function () {
    ($this->permit)(['reschedule_appointment' => 'team']);
    $ai = ($this->moves)('Estos son los horarios que hay. Cuando elijas, lo confirma el equipo.', '2027-01-08', null, '¿Me la pasas para el viernes?');
    expect($this->told())->toContain('Elegir no la mueve todavía')->and(($this->asked)())->toBe(0);
    $this->taps(ChatBookingIds::reschedule($this->appointment->id, aptAt('2027-01-08 11:00')));
    expect(($this->when)())->toBe('2027-01-07 15:00')->and(last($this->received()))->toStartWith('Le pedí al equipo mover tu cita de Limpieza dental para el viernes 8 de enero a las 11:00 am.');
    FakeAiGateway::install()->reply('¡Listo! Quedó para el viernes 8 de enero a las 11:00 am.');
    $this->allow($this->question())->assertOk();
    expect(($this->when)())->toBe('2027-01-08 11:00');
});

it('la sesión de un paquete vuelve o no según cuándo lo pidió', function () {
    $pack = ($this->in)(fn () => BookingPackage::query()->create(['workspace_id' => $this->ws->id, 'name' => '5 limpiezas', 'service_ids' => [$this->service->id], 'sessions' => 5, 'price' => '350000', 'valid_days' => 90, 'return_hours' => 24]));
    $purchase = ($this->in)(fn () => app(SellPackage::class)->register($this->ws, $pack, $this->contact, new ManualSale(amount: '350000', method: 'cash'), $this->owner->id));
    ($this->in)(function (): void {
        $this->appointment->forceDelete();
    });
    $this->taps(ChatBookingIds::book($this->service->id, aptAt('2027-01-07 15:00')));
    $this->appointment = ($this->in)(fn () => Appointment::query()->sole());
    expect(($this->in)(fn () => $purchase->refresh()->remaining))->toBe(4);
    ($this->permit)(['cancel_appointment' => 'team']);
    ($this->cancels)('Recuperas la sesión. Déjame confirmarlo con el equipo.', true);
    $q = $this->question();
    expect(array_column($q->proposal['fields'], 'text', 'label')['Su paquete'])->toBe('Recupera la sesión');
    FakeAiGateway::install()->reply('Listo, quedó cancelada y recuperaste la sesión.');
    $this->allow($q)->assertOk();
    expect(($this->in)(fn () => $purchase->refresh()->remaining))->toBe(5);
});

it('el enlace de un paquete es un cobro: con el equipo sale al autorizarlo, con el precio que se vio', function () {
    ($this->in)(fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'mode' => 'production', 'currency' => 'COP',
        'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'token-de-prueba']]));
    Http::fake(['api.mercadopago.com/*' => fn () => Http::response(['id' => 'pref-1', 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=1'], 201)]);
    $pack = ($this->in)(fn () => BookingPackage::query()->create(['workspace_id' => $this->ws->id, 'name' => '5 limpiezas', 'service_ids' => [$this->service->id], 'sessions' => 5, 'price' => '350000', 'valid_days' => 90, 'return_hours' => 24]));
    ($this->in)(fn () => AgentSettings::query()->sole()->forceFill(['charges' => ['enabled' => true]])->save());
    ($this->permit)(['charge' => 'team']);
    $wants = function (string $reply) use ($pack): void {
        FakeAiGateway::install()->callTool('send_package_link', ['package_id' => $pack->publicId()])->reply($reply);
        $this->says('Quiero el paquete de 5 limpiezas');
    };
    $wants('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $q = $this->question();
    $links = fn (): int => ($this->in)(fn () => PaymentLink::query()->count());
    expect($links())->toBe(0)->and($q->proposal['name'])->toBe('Mandar el enlace de un paquete')->and(array_column($q->proposal['fields'], 'text', 'label'))->toBe(['Paquete' => '5 limpiezas', 'Sesiones' => '5', 'Valor' => '$350.000']);
    // Le cambiaron el precio: el que se vio ya no vale.
    ($this->in)(fn () => $pack->forceFill(['price' => '400000'])->save());
    FakeAiGateway::install();
    expect($this->allow($q)->assertStatus(409)->json('message'))->toContain('ahora vale $400.000')->and($links())->toBe(0);
    ($this->in)(fn () => $pack->forceFill(['price' => '350000'])->save());
    FakeAiGateway::install()->reply('¡Listo! Tu paquete de 5 limpiezas vale $350.000 y lo pagas en este enlace.');
    $this->allow($q)->assertOk();
    expect($links())->toBe(1)->and(last($this->received()))->toContain('https://go.test/c/')->and(($this->in)(fn () => PaymentLink::query()->sole()->created_by))->toBe($this->owner->id);
    // «Mándamelo otra vez»: es el mismo.
    $wants('Claro, este es: vale $350.000.');
    expect($links())->toBe(1)->and(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(1);
});
