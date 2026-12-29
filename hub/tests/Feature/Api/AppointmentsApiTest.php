<?php

use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/ApiHelpers.php';
require_once __DIR__.'/../Bookings/BookingFixtures.php';

// Las citas desde otro sistema (0.80.0, docs/api-publica.md §7): por `ScheduleAppointment`, con los horarios y las reglas del servicio.
beforeEach(function () {
    apiEntitlements();
    $this->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class]);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $this->ws = $this->workspaceFor($this->userWith2fa());
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $this->connectedSite($this->ws);
    FakeMessageDispatcher::install();
    bookingFakeLeads();
    $this->service = bookingService($this->ws);
    $this->staff = bookingStaff($this->ws);
    bookingHours($this->ws);
    $this->contact = bookingContact($this->ws);
    [$this->token] = apiToken($this->ws, ['appointments:read', 'appointments:write']);
    $this->book = fn (array $data = [], array $headers = []) => $this->postJson('/api/v1/appointments', $data + ['contact_id' => $this->contact->publicId(), 'service_id' => $this->service->publicId(), 'start' => '2026-11-30T15:00:00Z'], apiHeaders($this->token, $headers));
    // Lo que diría la regla de un servicio (quién puede, si se paga antes).
    $this->decide = fn (BookingDecision $decision) => app()->instance(BookingRules::class, new class($decision) extends BookingRules
    {
        public function __construct(private BookingDecision $decision) {}

        public function decide(Workspace $ws, BookingService $service, ?Contact $contact, string $identity, ?string $place = null): BookingDecision
        {
            return $this->decision;
        }
    });
});

it('muestra los servicios y los mismos horarios libres que ve un cliente', function () {
    $this->getJson('/api/v1/booking-services', apiHeaders($this->token))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0', ['id' => $this->service->publicId(), 'name' => 'Valoración inicial', 'description' => null, 'duration_min' => 60, 'price' => '80000.00', 'plus_tax' => false, 'location' => 'onsite',
            'pay_before' => false, 'staff' => [['id' => $this->staff->publicId(), 'name' => 'Laura Gómez']]]);
    $url = '/api/v1/booking-services/'.$this->service->publicId().'/slots';
    $slots = $this->getJson("{$url}?date=2026-11-30&days=1", apiHeaders($this->token))->assertOk()->json('data');
    expect($slots[0])->toBe(['start' => '2026-11-30T14:00:00Z', 'end' => '2026-11-30T15:00:00Z', 'staff_id' => $this->staff->publicId()]); // con las 2 horas de anticipación
    $this->getJson("{$url}?date=2026-11-30&days=90", apiHeaders($this->token))->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->service->forceFill(['active' => false])->save());
    $this->getJson("{$url}?date=2026-11-30", apiHeaders($this->token))->assertNotFound();
    ($this->book)()->assertUnprocessable()->assertJsonPath('error.fields.service_id.0', 'No existe ese servicio o está apagado.');
});

it('agenda, mueve y cancela una cita, y avisa si el horario ya no está', function () {
    $id = ($this->book)(['notes' => 'Llamar al 300 555 1234'], ['Idempotency-Key' => 'cita-1'])->assertCreated()
        ->assertJsonPath('data.channel', 'api')->assertJsonPath('data.status', 'booked')->assertJsonPath('data.contact_id', $this->contact->publicId())
        ->assertJsonPath('data.notes', fn (string $n) => ! str_contains($n, '555 1234'))->json('data.id');
    ($this->book)(['notes' => 'Llamar al 300 555 1234'], ['Idempotency-Key' => 'cita-1'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
    ($this->book)()->assertStatus(409)->assertJsonPath('error.code', 'slot_taken');
    ($this->book)(['start' => '2026-11-30T13:00:00Z'])->assertStatus(409)->assertJsonPath('error.code', 'slot_taken'); // sin la anticipación mínima
    expect(Appointment::withoutWorkspaceScope()->count())->toBe(1);

    $this->postJson("/api/v1/appointments/{$id}/reschedule", ['start' => '2026-12-01T16:00:00Z'], apiHeaders($this->token))->assertOk()
        ->assertJsonPath('data.status', 'rescheduled')->assertJsonPath('data.starts_at', fn (string $at) => CarbonImmutable::parse($at)->equalTo('2026-12-01T16:00:00Z'));
    $this->postJson("/api/v1/appointments/{$id}/reschedule", ['start' => '2026-12-01T03:00:00Z'], apiHeaders($this->token))->assertStatus(409)->assertJsonPath('error.code', 'slot_taken');
    $this->getJson('/api/v1/appointments?from=2026-12-01T00:00:00Z&to=2026-12-02T00:00:00Z&status=rescheduled&contact_id='.$this->contact->publicId(), apiHeaders($this->token))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/appointments?to=2026-12-01T00:00:00Z', apiHeaders($this->token))->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/api/v1/appointments/{$id}/cancel", ['reason' => 'No puede'], apiHeaders($this->token))->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson("/api/v1/appointments/{$id}/cancel", [], apiHeaders($this->token))->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson("/api/v1/appointments/{$id}/reschedule", ['start' => '2026-12-01T16:00:00Z'], apiHeaders($this->token))->assertStatus(409)->assertJsonPath('error.code', 'conflict');
    expect(AuditLog::query()->where('action', 'like', 'appointment.%')->orderBy('id')->pluck('action')->all())->toBe(['appointment.created', 'appointment.reschedule', 'appointment.cancel']);

    // Desde otro negocio no existe.
    [$stranger] = apiToken($this->workspaceFor($this->userWith2fa()), ['appointments:read', 'appointments:write']);
    $this->getJson("/api/v1/appointments/{$id}", apiHeaders($stranger))->assertNotFound();
    $this->postJson("/api/v1/appointments/{$id}/cancel", [], apiHeaders($stranger))->assertNotFound();
    $this->getJson('/api/v1/booking-services', apiHeaders($stranger))->assertOk()->assertJsonCount(0, 'data');
});

it('dice con claridad cuando la regla del servicio no deja, se paga antes o el plan no la incluye', function () {
    foreach (['restricted' => 'Esta persona no cumple la regla de quién puede agendar «Valoración inicial».', 'max_reached' => 'Esta persona ya llegó al máximo de citas de «Valoración inicial».'] as $reason => $message) {
        ($this->decide)(new BookingDecision(allowed: false, reason: $reason));
        ($this->book)()->assertUnprocessable()->assertJsonPath('error.code', 'not_allowed')->assertJsonPath('error.message', $message)->assertJsonPath('error.fields.service_id.0', $reason);
    }
    ($this->decide)(new BookingDecision(allowed: true, payment: 'before', amount: '80000.00', currency: 'COP'));
    ($this->book)()->assertStatus(409)->assertJsonPath('error.code', 'payment_required');
    ($this->decide)(new BookingDecision(allowed: true));
    apiEntitlements(deny: ['bookings']);
    ($this->book)()->assertStatus(402)->assertJsonPath('error.code', 'plan_required');
    expect(Appointment::withoutWorkspaceScope()->count())->toBe(0);

    apiEntitlements();
    $id = ($this->book)()->assertCreated()->json('data.id');
    Appointment::withoutWorkspaceScope()->update(['payment_status' => 'paid']);
    $this->postJson("/api/v1/appointments/{$id}/cancel", [], apiHeaders($this->token))->assertStatus(409)->assertJsonPath('error.code', 'paid_appointment');
    expect(Appointment::withoutWorkspaceScope()->sole()->status)->toBe('booked');
});
