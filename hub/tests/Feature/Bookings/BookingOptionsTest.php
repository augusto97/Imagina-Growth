<?php

use App\Domain\Bookings\Actions\BookAppointment;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Las opciones nuevas de la agenda (0.59.0): tiempo libre antes y después, cada cuánto se ofrecen las horas, tope de
 * citas por día, preguntas propias al agendar, el lugar con su detalle, la página al estilo de Calendly con logo,
 * portada, textos, campos, política, mensaje final y redirección, y su vista previa en vivo. Prefijo: «bop».
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class]);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    [$this->site] = $this->connectedSite($this->ws);
    $this->fake = FakeMessageDispatcher::install();
    bookingFakeLeads();
    $this->api = "/api/w/{$this->ws->publicId()}/bookings";
    $this->base = '/p/'.$this->site->public_key;
});

/** @return list<string> las horas libres del lunes 30 en Bogotá */
function bopTimes(object $test, mixed $service): array
{
    $ws = $test->ws;

    return bookingIn($ws, fn () => array_map(fn ($s) => $s['start']->setTimezone('America/Bogota')->format('H:i'),
        app(SlotFinder::class)->slots($ws, $service->fresh(), CarbonImmutable::parse('2026-11-30', 'America/Bogota'), 1)));
}

it('ofrece las horas cada cuánto diga el servicio y respeta el tiempo libre antes y después de cada cita', function () {
    $service = bookingService($this->ws, ['duration_min' => 30, 'slot_interval_min' => 60]);
    bookingHours($this->ws, null, [1], '09:00', '13:00');
    expect(bopTimes($this, $service))->toBe(['09:00', '10:00', '11:00', '12:00']);

    bookingIn($this->ws, fn () => $service->forceFill(['slot_interval_min' => 30, 'buffer_before_min' => 60, 'buffer_min' => 0])->save());
    $contact = bookingContact($this->ws);
    bookingIn($this->ws, fn () => app(BookAppointment::class)->handle($this->ws, $service->fresh(), CarbonImmutable::parse('2026-11-30T16:00:00Z'), null, $contact->id, 'manual'));
    // La cita de 11:00 pide una hora libre antes (desde las 10:00), y la que siga también: la próxima es a las 12:30.
    expect(bopTimes($this, $service))->toBe(['09:00', '09:30', '12:30']);

    // 30 min antes y 30 después: el tiempo libre entre dos citas no se suma (a las 10:00 cabe, con 30 min de por medio).
    bookingIn($this->ws, fn () => $service->forceFill(['buffer_before_min' => 30, 'buffer_min' => 30])->save());
    expect(bopTimes($this, $service))->toBe(['09:00', '09:30', '10:00', '12:00', '12:30']);
});

it('no ofrece más horas en un día que llegó a su tope de citas', function () {
    $service = bookingService($this->ws, ['duration_min' => 60, 'max_per_day' => 1]);
    bookingHours($this->ws, null, [1, 2], '09:00', '12:00');
    $contact = bookingContact($this->ws);
    bookingIn($this->ws, fn () => app(BookAppointment::class)->handle($this->ws, $service->fresh(), CarbonImmutable::parse('2026-11-30T14:00:00Z'), null, $contact->id, 'manual'));

    $days = bookingIn($this->ws, fn () => collect(app(SlotFinder::class)->slots($this->ws, $service->fresh(), CarbonImmutable::parse('2026-11-30', 'America/Bogota'), 2))
        ->map(fn ($s) => $s['start']->setTimezone('America/Bogota')->format('Y-m-d'))->unique()->values()->all());
    expect($days)->toBe(['2026-12-01']);
});

it('el panel guarda las preguntas, el lugar, el color y los tiempos del servicio, y rechaza lo que no sirve', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/services", [
        'name' => 'Limpieza dental', 'duration_min' => 45, 'location' => 'online', 'location_detail' => 'https://meet.example.com/abc',
        'color' => '#10b981', 'buffer_before_min' => 10, 'buffer_min' => 5, 'slot_interval_min' => 30, 'max_per_day' => 6,
        'questions' => [
            ['label' => '¿Es tu primera vez?', 'type' => 'select', 'required' => true, 'options' => ['Sí', 'No', ' ']],
            ['label' => 'Cuéntanos qué te molesta', 'type' => 'textarea'],
        ],
    ])->assertCreated()->assertJsonPath('color', '#10b981')->assertJsonPath('slot_interval_min', 30)->assertJsonPath('max_per_day', 6)
        ->assertJsonPath('buffer_before_min', 10)->assertJsonPath('location_detail', 'https://meet.example.com/abc')
        ->assertJsonPath('questions.0.options', ['Sí', 'No'])->assertJsonPath('questions.1.required', false);
    expect($res->json('questions.0.id'))->toMatch('/^q[a-z0-9]{3,12}$/');

    $id = $res->json('id');
    // El ID de la pregunta se conserva al editarla (amarra las respuestas).
    $this->actingAs($this->owner)->patchJson("{$this->api}/services/{$id}", ['questions' => [['id' => $res->json('questions.0.id'), 'label' => '¿Primera vez?', 'type' => 'text']]])
        ->assertOk()->assertJsonPath('questions.0.id', $res->json('questions.0.id'));
    $this->actingAs($this->owner)->patchJson("{$this->api}/services/{$id}", ['questions' => [['label' => 'Elige', 'type' => 'select', 'options' => []]]])
        ->assertUnprocessable();
    $this->actingAs($this->owner)->patchJson("{$this->api}/services/{$id}", ['slot_interval_min' => 7])->assertUnprocessable()->assertJsonValidationErrors('slot_interval_min');
    $this->actingAs($this->owner)->patchJson("{$this->api}/services/{$id}", ['color' => 'verde'])->assertUnprocessable()->assertJsonValidationErrors('color');
    $this->actingAs($this->owner)->patchJson("{$this->api}/services/{$id}", ['location' => 'whatsapp'])->assertOk()->assertJsonPath('location', 'whatsapp');
});

it('la página pide las preguntas del servicio, las valida y las guarda cifradas con la cita', function () {
    $service = bookingService($this->ws, ['questions' => [
        ['id' => 'qprimera', 'label' => '¿Es tu primera vez?', 'type' => 'select', 'required' => true, 'options' => ['Sí', 'No']],
        ['id' => 'qnota', 'label' => '¿Tomas algún medicamento?', 'type' => 'text', 'required' => false, 'options' => []],
    ]]);
    bookingHours($this->ws);
    $details = "{$this->base}/reservar/valoracion?hora=2026-11-30T15:00:00Z";
    $this->get($details)->assertOk()->assertSee('¿Es tu primera vez?')->assertSee('name="answers[qprimera]"', false)->assertSee('¿Tomas algún medicamento?');

    $form = ['start' => '2026-11-30T15:00:00Z', 'name' => 'Ana María Ruiz', 'phone' => '300 123 4567', 't' => bookingStamp($this->ws)];
    $this->post("{$this->base}/reservar/valoracion", $form)->assertStatus(422)->assertSee('Responde esta pregunta');
    $this->post("{$this->base}/reservar/valoracion", $form + ['answers' => ['qprimera' => 'Tal vez']])->assertStatus(422)->assertSee('Elige una de las opciones');
    $this->post("{$this->base}/reservar/valoracion", $form + ['answers' => ['qprimera' => 'Sí', 'qnota' => 'Ninguno', 'qotra' => 'x']])->assertStatus(303);

    $a = bookingIn($this->ws, fn () => Appointment::query()->sole());
    expect($a->answers)->toBe([['id' => 'qprimera', 'label' => '¿Es tu primera vez?', 'value' => 'Sí'], ['id' => 'qnota', 'label' => '¿Tomas algún medicamento?', 'value' => 'Ninguno']])
        ->and((string) DB::table('appointments')->where('id', $a->id)->value('answers'))->not->toContain('Ninguno');

    // El panel las ve en el detalle de la cita (no en la lista).
    $this->actingAs($this->owner)->getJson("{$this->api}/appointments/{$a->publicId()}")->assertOk()
        ->assertJsonPath('answers.0', ['label' => '¿Es tu primera vez?', 'value' => 'Sí'])->assertJsonPath('service.name', 'Valoración inicial')
        ->assertJsonPath('manage_url', BookingSettings::manageUrl($this->ws, (string) $a->manage_token));
    expect($this->actingAs($this->owner)->getJson("{$this->api}/appointments?from=2026-11-30&to=2026-12-01")->assertOk()->json('data.0'))->not->toHaveKey('answers');

    // Y salen en la exportación de datos de la persona (Ley 1581).
    $export = bookingIn($this->ws, fn () => app(ExportContactData::class)->handle($this->ws, Contact::query()->findOrFail($a->contact_id)));
    expect(json_encode($export))->toContain('Tomas alg')->toContain('Ninguno');
});

it('la página sigue lo que el negocio quiere mostrar y pedir', function () {
    bookingService($this->ws, ['location_detail' => 'Calle 85 # 12-30, Bogotá']);
    bookingHours($this->ws);
    $this->actingAs($this->owner)->putJson("{$this->api}/settings", [
        'show_price' => false, 'show_duration' => false, 'require_phone' => true, 'ask_email' => false, 'ask_notes' => true,
        'notes_label' => '¿Qué te gustaría mejorar?', 'policy' => 'Cancela con 24 horas de anticipación.',
    ])->assertOk();

    $this->get("{$this->base}/reservar/valoracion")->assertOk()->assertDontSee('$80.000 COP')->assertDontSee('60 min')->assertSee('Calle 85 # 12-30, Bogotá');
    $this->get("{$this->base}/reservar/valoracion?hora=2026-11-30T15:00:00Z")->assertOk()
        ->assertSee('¿Qué te gustaría mejorar?')->assertSee('Cancela con 24 horas de anticipación.')->assertDontSee('name="email"', false);
    $this->post("{$this->base}/reservar/valoracion", ['start' => '2026-11-30T15:00:00Z', 'name' => 'Ana Ruiz', 'email' => 'ana@example.com', 't' => bookingStamp($this->ws)])
        ->assertStatus(422)->assertSee('Revisa los campos marcados');

    $this->actingAs($this->owner)->putJson("{$this->api}/settings", ['ask_notes' => false])->assertOk();
    $this->get("{$this->base}/reservar/valoracion?hora=2026-11-30T15:00:00Z")->assertOk()->assertDontSee('name="notes"', false);
});

it('la confirmación trae Outlook, el lugar completo, el mensaje propio y el «Continuar» a la página del negocio', function () {
    bookingService($this->ws, ['location' => 'online', 'location_detail' => 'https://meet.example.com/consulta']);
    bookingHours($this->ws);
    $this->actingAs($this->owner)->putJson("{$this->api}/settings", ['redirect_url' => 'http://inseguro.example.com'])->assertUnprocessable()->assertJsonValidationErrors('redirect_url');
    $this->actingAs($this->owner)->putJson("{$this->api}/settings", ['redirect_url' => 'https://clinica.example.com/gracias', 'success_message' => 'Llega 10 minutos antes.'])->assertOk();

    // Antes de agendar, el enlace de la videollamada no se muestra.
    $this->get("{$this->base}/reservar/valoracion")->assertOk()->assertDontSee('meet.example.com');
    $this->post("{$this->base}/reservar/valoracion", ['start' => '2026-11-30T15:00:00Z', 'name' => 'Ana Ruiz', 'phone' => '300 123 4567', 't' => bookingStamp($this->ws)])->assertStatus(303);
    $a = bookingIn($this->ws, fn () => Appointment::query()->sole());
    $url = "{$this->base}/cita/{$a->manage_token}";

    $html = $this->get("{$url}?ok=nueva")->assertOk()->assertSee('Llega 10 minutos antes.')->assertSee('Unirse')->assertSee('Continuar')
        ->assertSee('content="8;url=https://clinica.example.com/gracias"', false)->getContent();
    expect($html)->toContain('https://outlook.live.com/calendar/0/deeplink/compose?')->toContain('startdt=2026-11-30T15%3A00%3A00Z')
        ->toContain('https://meet.example.com/consulta');
    // Solo la confirmación lleva a la página del negocio; volver al enlace de la cita no.
    $this->get($url)->assertOk()->assertDontSee('Continuar');
    expect($this->get("{$url}/calendario.ics")->getContent())->toContain('LOCATION:'.'Pinturas La 14 (en línea) · https://meet.example.com/consulta');

    $mail = collect($this->fake->dispatched)->first(fn ($m) => isset($m->context['text']));
    expect($mail)->toBeNull(); // sin correo ni WhatsApp de la persona no sale aviso…
    $contact = bookingContact($this->ws, ['email' => 'rosa@example.com', 'phone' => null, 'first_name' => 'Rosa']);
    bookingIn($this->ws, fn () => app(BookAppointment::class)->handle($this->ws, BookingService::query()->sole(), CarbonImmutable::parse('2026-12-01T15:00:00Z'), null, $contact->id, 'manual'));
    $mail = collect($this->fake->dispatched)->first(fn ($m) => isset($m->context['text']));
    expect((string) ($mail?->context['text'] ?? ''))->toContain('en línea: https://meet.example.com/consulta');
});

it('sube el logo y la portada, los sirve solo mientras estén en los ajustes y los borra', function () {
    Storage::fake('local');
    config(['igr-capture.disk' => 'local']);
    bookingService($this->ws);
    bookingHours($this->ws);
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($marketing)->postJson("{$this->api}/page/images", ['kind' => 'logo', 'file' => UploadedFile::fake()->image('logo.png', 600, 200)])->assertForbidden();

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/page/images", ['kind' => 'logo', 'file' => UploadedFile::fake()->image('logo.png', 900, 300)])->assertOk();
    $name = $res->json('settings.logo');
    expect($name)->toMatch('/^logo-[a-z0-9]{24}\.(png|jpg)$/')->and($res->json('images.logo'))->toEndWith("/reservar/i/{$name}");
    $this->actingAs($this->owner)->postJson("{$this->api}/page/images", ['kind' => 'cover', 'file' => UploadedFile::fake()->image('portada.jpg', 2400, 800)])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->api}/page/images", ['kind' => 'cover', 'file' => UploadedFile::fake()->create('virus.png', 10, 'image/png')])->assertUnprocessable();

    $img = $this->get("{$this->base}/reservar/i/{$name}")->assertOk()->assertHeader('Content-Type', str_ends_with($name, '.png') ? 'image/png' : 'image/jpeg');
    expect($img->headers->get('Cache-Control'))->toContain('immutable');
    $this->get("{$this->base}/reservar/valoracion")->assertOk()->assertSee("/reservar/i/{$name}", false)->assertSee('class="cover"', false);
    $this->get("{$this->base}/reservar/i/logo-".str_repeat('a', 24).'.png')->assertNotFound();

    $this->actingAs($this->owner)->deleteJson("{$this->api}/page/images/logo")->assertOk()->assertJsonPath('settings.logo', null);
    $this->get("{$this->base}/reservar/i/{$name}")->assertNotFound();
    expect(Storage::disk('local')->exists("bookings/{$this->ws->id}/{$name}"))->toBeFalse();
});

it('la vista previa pinta los ajustes sin guardar, no agenda y no sirve en otro negocio', function () {
    bookingService($this->ws);
    bookingHours($this->ws);
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($marketing)->postJson("{$this->api}/page-preview", ['color' => '#16a34a'])->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->api}/page-preview", ['redirect_url' => 'ftp://x'])->assertUnprocessable();

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/page-preview", ['color' => '#16a34a', 'success_message' => 'Te esperamos con café.', 'enabled' => false])->assertOk();
    $token = $res->json('token');
    expect($res->json('url'))->toEndWith("/reservar?vista={$token}");

    // El marco de la vista previa no corre scripts: la página tampoco los trae (el navegador avisaría en la consola).
    $this->get("{$this->base}/reservar?vista={$token}")->assertOk()->assertSee('--accent: #16a34a', false)->assertSee('Vista previa')
        ->assertSee("vista={$token}", false)->assertDontSee('<script', false);
    $this->get("{$this->base}/reservar/valoracion?vista={$token}&hora=2026-11-30T15:00:00Z")->assertOk()->assertSee('disabled', false);
    $this->get("{$this->base}/reservar?vista={$token}&paso=confirmacion")->assertOk()->assertSee('Tu cita quedó agendada')->assertSee('Te esperamos con café.')
        ->assertDontSee('<script', false);
    // Nada quedó guardado: la página real sigue con su color y abierta.
    expect(BookingSettings::for($this->ws->fresh())['color'])->toBeNull();
    $this->get("{$this->base}/reservar")->assertOk()->assertDontSee('#16a34a', false)->assertDontSee('Vista previa')->assertSee('<script', false);

    // El token de este negocio no cambia la página de otro.
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro');
    $other->forceFill(['timezone' => 'America/Bogota'])->save();
    [$otherSite] = $this->connectedSite($other);
    bookingService($other);
    bookingHours($other);
    $this->get("/p/{$otherSite->public_key}/reservar?vista={$token}")->assertOk()->assertDontSee('#16a34a', false)->assertDontSee('Vista previa');
});
