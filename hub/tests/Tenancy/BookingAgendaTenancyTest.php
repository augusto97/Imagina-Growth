<?php

use App\Domain\Bookings\Actions\BookAppointment;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Support\BookingPagePreview;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Feature/Bookings/BookingFixtures.php';

/*
 * La agenda rediseñada (0.59.0) no cruza negocios: el detalle de una cita (con sus respuestas), las imágenes de la
 * página, la vista previa y los servicios con preguntas son siempre del espacio de trabajo de la ruta. Prefijo: «bat».
 */

beforeEach(function () {
    Queue::fake([SyncAppointmentCalendar::class]);
    Storage::fake('local');
    config(['igr-capture.disk' => 'local']);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    FakeMessageDispatcher::install();
    bookingFakeLeads();
    $this->owner = $this->userWith2fa();
    $this->a = $this->workspaceFor($this->owner);
    $this->a->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $this->api = "/api/w/{$this->a->publicId()}/bookings";
    bookingService($this->a);

    // El otro negocio: su servicio con preguntas, su cita con respuestas y su logo.
    $this->bOwner = $this->userWith2fa();
    $this->b = $this->workspaceFor($this->bOwner, 'Otro negocio');
    $this->b->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $this->bService = bookingService($this->b, ['questions' => [['id' => 'qsecreto', 'label' => 'Dato privado', 'type' => 'text', 'required' => false, 'options' => []]]]);
    bookingHours($this->b);
    $contact = bookingContact($this->b);
    $this->bAppointment = bookingIn($this->b, fn () => app(BookAppointment::class)->handle($this->b, $this->bService, CarbonImmutable::parse('2026-12-01T15:00:00Z'), null, $contact->id,
        answers: [['id' => 'qsecreto', 'label' => 'Dato privado', 'value' => 'Solo de B']]));
    $this->bLogo = $this->actingAs($this->bOwner)->postJson("/api/w/{$this->b->publicId()}/bookings/page/images", ['kind' => 'logo', 'file' => UploadedFile::fake()->image('logo.png', 400, 200)])
        ->assertOk()->json('settings.logo');
});

it('el detalle de una cita de otro negocio no se abre ni con su ID público', function () {
    $this->actingAs($this->owner)->getJson("{$this->api}/appointments/{$this->bAppointment->publicId()}")->assertNotFound();
    $this->actingAs($this->bOwner)->getJson("/api/w/{$this->b->publicId()}/bookings/appointments/{$this->bAppointment->publicId()}")->assertOk()
        ->assertJsonPath('answers.0.value', 'Solo de B');
    // Y alguien de A no entra a la agenda de B.
    $this->actingAs($this->owner)->getJson("/api/w/{$this->b->publicId()}/bookings/appointments/{$this->bAppointment->publicId()}")->assertNotFound();
});

it('las imágenes de la página son de su negocio: ni se sirven con otra clave ni se borran desde otro', function () {
    $this->get('/p/'.$this->a->publicId().'/reservar/i/'.$this->bLogo)->assertNotFound();
    $this->get('/p/'.$this->b->publicId().'/reservar/i/'.$this->bLogo)->assertOk();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/page/images/logo")->assertOk();
    expect(BookingSettings::for($this->b->fresh())['logo'])->toBe($this->bLogo)
        ->and(Storage::disk('local')->exists("bookings/{$this->b->id}/{$this->bLogo}"))->toBeTrue();
});

it('la vista previa de un negocio no pinta ni guarda nada en otro', function () {
    $token = $this->actingAs($this->owner)->postJson("{$this->api}/page-preview", ['color' => '#dc2626'])->assertOk()->json('token');
    expect(BookingPagePreview::get($this->b, $token))->toBeNull()
        ->and(BookingPagePreview::get($this->a, $token))->toMatchArray(['color' => '#dc2626']);
    $this->get('/p/'.$this->b->publicId()."/reservar?vista={$token}")->assertOk()->assertDontSee('#dc2626', false);
    expect(BookingSettings::for($this->b->fresh())['color'])->toBeNull()->and(BookingSettings::for($this->a->fresh())['color'])->toBeNull();
});

it('las preguntas y el detalle del lugar de otro negocio no salen en la lista de servicios', function () {
    $names = collect($this->actingAs($this->owner)->getJson($this->api)->assertOk()->json('services'))->pluck('questions')->flatten(1)->pluck('label')->all();
    expect($names)->not->toContain('Dato privado');
    $this->actingAs($this->owner)->patchJson("{$this->api}/services/{$this->bService->publicId()}", ['questions' => []])->assertNotFound();
    expect(bookingIn($this->b, fn () => $this->bService->fresh()->questionList()))->toHaveCount(1);
});

it('cuántas citas hay cada día no cuenta las de otro negocio, ni con los ID de su gente (0.84.0)', function () {
    $range = 'from=2026-11-30T05:00:00Z&to=2026-12-31T05:00:00Z&top=3';
    foreach (['', '&services='.$this->bService->publicId()] as $filter) {
        $this->actingAs($this->owner)->getJson("{$this->api}/appointment-days?{$range}{$filter}")->assertOk()
            ->assertExactJson(['days' => [], 'statuses' => ['pending' => 0, 'confirmed' => 0, 'completed' => 0, 'no_show' => 0, 'cancelled' => 0], 'data' => [], 'holds' => [],
                'counts' => ['held' => 0, 'unplaced' => 0, 'refund_due' => 0, 'balance' => 0]]);
    }
    $this->getJson("/api/w/{$this->b->publicId()}/bookings/appointment-days?{$range}")->assertNotFound();
    $this->actingAs($this->bOwner)->getJson("/api/w/{$this->b->publicId()}/bookings/appointment-days?{$range}")->assertOk()->assertJsonPath('days.2026-12-01.count', 1);
});

it('el horario de las citas de otro negocio no se lee ni se mezcla con el propio (0.84.0)', function () {
    // El otro negocio tiene uno aparte; este, ninguno.
    $this->actingAs($this->owner)->getJson("{$this->api}/hours")->assertOk()->assertExactJson(['own' => false, 'differs' => false, 'text' => null, 'in_use' => true]);
    $this->getJson($this->api)->assertOk()->assertJsonPath('hours', ['own' => false, 'differs' => false, 'general' => null])->assertJsonCount(0, 'availability');
    $this->getJson("/api/w/{$this->b->publicId()}/bookings/hours")->assertNotFound();

    // Volver al de Tu negocio en este no toca el del otro.
    $this->putJson("{$this->api}/availability", ['rows' => [], 'exceptions' => [['date' => '2026-12-24', 'closed' => true]]])->assertOk();
    $this->actingAs($this->bOwner)->getJson("/api/w/{$this->b->publicId()}/bookings/hours")->assertOk()->assertJson(['own' => true, 'differs' => true, 'text' => 'Lunes a viernes de 9:00 a 12:00.']);
});
