<?php

use App\Domain\Bookings\Access\SendRequestedLink;
use App\Domain\Bookings\Actions\BookAppointment;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Http\Public\UnpaidHolds;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingAccessLink;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\IdentityInput;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Support\LinkRewriter;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/BookingRulesFixtures.php';

/*
 * La página de reservas con reglas y el enlace personal (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.2, §5.3 y §8.9):
 * no dice quién es cliente, y con su enlace cada quien agenda lo suyo sin escribir sus datos.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class, SendRequestedLink::class]);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $this->ws = $this->workspaceFor($this->userWith2fa());
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO', 'currency' => 'COP'])->save();
    [$this->site] = $this->connectedSite($this->ws);
    $this->fake = FakeMessageDispatcher::install();
    bookingFakeLeads();
    bookingHours($this->ws);
    $this->public = bookingService($this->ws);
    $this->base = '/p/'.$this->site->public_key.'/reservar';
    $this->person = fn (array $input, array $tags = []) => bookingIn($this->ws, function () use ($input, $tags) {
        $id = app(IdentityResolver::class)->resolve($this->ws, null, new IdentityInput(...$input + ['verified' => true]), CarbonImmutable::now())['contact_id'];

        return tap(Contact::query()->findOrFail($id), fn (Contact $c) => $c->forceFill(['tags' => $tags])->save());
    });
    $this->carlos = ($this->person)(['email' => 'carlos@example.com', 'phone' => '+573005554567', 'firstName' => 'Carlos', 'lastName' => 'Pérez'], ['Plan de soporte']);
    $this->plan = fn (array $attrs = []) => bookingService($this->ws, $attrs + ['name' => 'Soporte de tu plan', 'slug' => 'soporte', 'access' => 'restricted', 'access_rule' => ['tags' => ['plan de soporte']]]);
    $this->paid = fn (array $attrs = []) => bookingService($this->ws, $attrs + ['name' => 'Soporte por horas', 'slug' => 'horas', 'payment_mode' => 'before', 'free_rule' => ['tags' => ['plan de soporte']]]);
    $this->form = fn (array $more = []) => $more + ['start' => '2026-12-01T15:00:00Z', 'name' => 'Ana Ruiz', 'phone' => '300 123 4567', 't' => bookingStamp($this->ws)];
    $this->count = fn () => bookingIn($this->ws, fn () => Appointment::query()->count());
});

/** `ScheduleAppointment` es de quien aparta y cobra: aquí solo importa qué hace la página con lo que responde. */
function accessHold($test, string $status = 'held', array $attrs = []): BookingHold
{
    return bookingHold($test->ws, $test->carlos, $test->public, $attrs + ['status' => $status, 'payment_link_id' => null]);
}

it('un servicio para algunas personas, solo del chat o que no se puede cobrar responde igual que uno que no existe', function () {
    ($this->plan)();
    ($this->paid)();
    bookingService($this->ws, ['name' => 'Solo por el chat', 'slug' => 'chat', 'on_page' => false]);
    $missing = $this->get("{$this->base}/no-existe")->assertNotFound();
    $post = $this->post("{$this->base}/no-existe", ($this->form)())->assertNotFound();

    foreach (['soporte', 'chat', 'horas'] as $slug) {
        expect($this->get("{$this->base}/{$slug}")->assertNotFound()->getContent())->toBe($missing->getContent(), $slug)
            ->and($this->post("{$this->base}/{$slug}", ($this->form)(['phone' => '300 555 4567', 'email' => 'carlos@example.com']))->assertNotFound()->getContent())->toBe($post->getContent(), $slug);
    }
    // La lista tampoco los nombra: queda uno solo y va directo a ese.
    $this->get($this->base)->assertOk()->assertSee('Valoración inicial')->assertDontSee('Soporte')->assertDontSee('Solo por el chat')->assertDontSee('Todos los servicios');
    expect(($this->count)())->toBe(0);
});

it('un servicio de pago dice cuánto es, cuánto se guarda la hora y si se devuelve, aunque el negocio no muestre precios', function () {
    rulesAccount($this->ws);
    ($this->paid)(['hold_minutes' => 60, 'refund_hours' => 24]);
    $this->ws->forceFill(['settings' => ['bookings' => ['show_price' => false]] + (array) $this->ws->settings])->save();

    $this->get($this->base)->assertOk()->assertSee('$80.000 COP · se paga al agendar')->assertDontSee('Sin costo');
    $this->get("{$this->base}/horas?hora=2026-12-01T15:00:00Z")->assertOk()->assertSee('Continuar al pago')->assertSee('Te apartamos la hora 1 hora mientras pagas.')
        ->assertSee('Si cancelas con 24 horas o más de anticipación, te devolvemos el pago.');
    // Uno que no se paga aquí sigue como siempre.
    $this->get("{$this->base}/valoracion?hora=2026-12-01T15:00:00Z")->assertOk()->assertSee('Agendar cita')->assertDontSee('Continuar al pago')->assertDontSee('$80.000');
});

it('el teléfono de un cliente con plan escrito en la página no da la hora gratis ni muestra lo suyo', function () {
    rulesAccount($this->ws);
    ($this->plan)();
    ($this->paid)();
    $asked = null;
    app()->instance(BookingRules::class, new class($asked) extends BookingRules
    {
        public function __construct(private mixed &$asked) {}

        public function decide($ws, $service, $contact, string $identity, ?string $place = null): BookingDecision
        {
            $this->asked = parent::decide($ws, $service, $contact, $identity, $place);

            return $this->asked;
        }
    });
    $this->post("{$this->base}/horas", ($this->form)(['name' => 'Otra Persona', 'phone' => '300 555 4567', 'email' => 'carlos@example.com']));

    expect($asked->payment)->toBe('before')->and($asked->because)->toBeNull();
});

it('lo que alguien escribe no dice si esa persona ya nos conoce ni qué ha usado', function () {
    $once = bookingService($this->ws, ['name' => 'Asesoría', 'slug' => 'asesoria', 'max_per_contact' => 1]);
    rulesAppointment($this->ws, $once, $this->carlos, '2026-11-20 10:00', 'completed');

    $this->post("{$this->base}/asesoria", ($this->form)(['phone' => '300 555 4567']))->assertStatus(422)->assertSee('No pudimos agendar con esos datos')
        ->assertDontSee('Carlos')->assertDontSee('noviembre')->assertDontSee('máximo');
    $this->post("{$this->base}/asesoria", ($this->form)())->assertStatus(303);
    expect(($this->count)())->toBe(2);
});

it('con su enlace ve lo suyo y agenda sin escribir sus datos', function () {
    rulesAccount($this->ws);
    ($this->plan)();
    ($this->paid)();
    [$link, $token] = bookingAccessLink($this->ws, $this->carlos);
    $mine = "{$this->base}/mi/{$token}";

    $this->get($mine)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee('Hola, Carlos. Agenda tu cita')->assertSee('Carlos P. (••• 4567)')->assertSee('Soporte de tu plan')->assertSee('Sin costo para ti')
        ->assertSee("{$mine}/soporte", false)->assertDontSee('Pérez')->assertDontSee('5554567');
    $this->get("{$mine}/soporte?hora=2026-12-01T15:00:00Z")->assertOk()->assertSee('La cita queda a nombre de Carlos P. (••• 4567).')
        ->assertDontSee('name="phone"', false)->assertDontSee('name="name"', false)->assertDontSee('name="consent', false)->assertSee("action=\"http://localhost{$mine}/soporte\"", false);

    // Lo que mande de más no cambia de quién es la cita.
    $before = bookingIn($this->ws, fn () => Contact::query()->count());
    $res = $this->post("{$mine}/soporte", ($this->form)(['name' => 'Otra Persona', 'phone' => '310 000 0000']))->assertStatus(303);
    expect($res->headers->get('Location'))->toContain('/cita/', '?ok=nueva')->not->toContain($token)
        ->and(bookingIn($this->ws, fn () => Appointment::query()->sole()->contact_id))->toBe($this->carlos->id)
        ->and(bookingIn($this->ws, fn () => Contact::query()->count()))->toBe($before);

    // Sirve varias veces; las páginas de una misma visita cuentan una.
    $this->travel(2)->hours();
    $this->get($mine)->assertOk();
    expect(bookingIn($this->ws, fn () => $link->refresh()->uses))->toBe(2);
});

it('con su enlace, lo que ya usó sale con el porqué y no se puede repetir', function () {
    $once = ($this->plan)(['max_per_contact' => 1]);
    rulesAppointment($this->ws, $once, $this->carlos, '2026-11-20 10:00', 'completed');
    [, $token] = bookingAccessLink($this->ws, $this->carlos);

    $this->get("{$this->base}/mi/{$token}")->assertOk()->assertSee('Soporte de tu plan')->assertSee('Ya lo agendaste')->assertDontSee("/mi/{$token}/soporte", false);
    // Un segundo toque a «Agendar» vuelve a su lista, no a un error.
    $this->post("{$this->base}/mi/{$token}/soporte", ($this->form)())->assertStatus(303)->assertRedirect("{$this->base}/mi/{$token}");
    expect(($this->count)())->toBe(1);
});

it('un enlace vencido, anulado, inventado o de otro negocio responde lo mismo', function () {
    ($this->plan)();
    $other = $this->workspaceFor($this->userWith2fa());
    [$otherSite] = $this->connectedSite($other, 'otra.co');
    bookingService($other);
    [, $expired] = bookingAccessLink($this->ws, $this->carlos, ['expires_at' => now()->subMinute()]);
    [, $revoked] = bookingAccessLink($this->ws, $this->carlos, ['revoked_at' => now()]);
    [, $good] = bookingAccessLink($this->ws, $this->carlos);
    [, $foreign] = bookingAccessLink($other, bookingContact($other));
    $unknown = $this->get("{$this->base}/mi/".Str::random(40))->assertNotFound()->assertSee('Este enlace ya no sirve')->assertSee('Pedir otro enlace');

    foreach ([$expired, $revoked, $foreign, 'corto', $good.'x'] as $token) {
        expect($this->get("{$this->base}/mi/{$token}")->assertNotFound()->getContent())->toBe($unknown->getContent())
            ->and($this->post("{$this->base}/mi/{$token}/valoracion", ($this->form)())->assertNotFound()->getContent())->toBe($unknown->getContent());
    }
    $this->get("/p/{$otherSite->public_key}/reservar/mi/{$good}")->assertNotFound()->assertDontSee('Carlos');
    expect(($this->count)())->toBe(0);
});

it('sigue a la persona si unieron su perfil y deja de servir si la borraron', function () {
    ($this->plan)();
    $old = bookingContact($this->ws, ['email' => 'viejo@example.com', 'phone' => null]);
    [, $token] = bookingAccessLink($this->ws, $old);
    $old->forceFill(['merged_into_id' => $this->carlos->id])->saveQuietly();
    $this->get("{$this->base}/mi/{$token}")->assertOk()->assertSee('Hola, Carlos.');

    bookingIn($this->ws, fn () => Contact::query()->whereKey([$old->id, $this->carlos->id])->delete());
    $this->get("{$this->base}/mi/{$token}")->assertNotFound()->assertSee('Este enlace ya no sirve');
});

it('ofrece pedir el enlace solo si hay algo que abre, y responde lo mismo exista o no la cuenta', function () {
    $ask = "{$this->base}/mi-enlace";
    $this->get($this->base)->assertOk()->assertDontSee('Pide tu enlace');
    $this->get($ask)->assertNotFound();
    ($this->plan)();
    $this->get($this->base)->assertOk()->assertSee('Pide tu enlace para agendar con lo que tienes.')->assertSee($ask, false);
    $this->get($ask)->assertOk()->assertSee('Enviarme el enlace');

    $known = $this->post($ask, ['email' => 'carlos@example.com', 't' => bookingStamp($this->ws)])->assertStatus(303);
    $unknown = $this->post($ask, ['email' => 'nadie@example.com', 't' => bookingStamp($this->ws)])->assertStatus(303);
    expect($known->headers->get('Location'))->toBe($unknown->headers->get('Location'))->and($known->getContent())->toBe($unknown->getContent());
    $this->get($known->headers->get('Location'))->assertOk()->assertSee('Si ese correo tiene acceso, en unos minutos te llega un enlace para agendar.');
    // La petición no busca ni manda nada: lo decide la cola, con el correo cifrado.
    Queue::assertPushed(SendRequestedLink::class, 2);
    expect($this->fake->dispatched)->toBe([])->and(is_subclass_of(SendRequestedLink::class, ShouldBeEncrypted::class))->toBeTrue();

    // Un robot ve lo mismo y no pide nada; un correo mal escrito o una página vieja lo dicen.
    $this->post($ask, ['email' => 'carlos@example.com', 'website' => 'x', 't' => bookingStamp($this->ws)])->assertStatus(303);
    Queue::assertPushed(SendRequestedLink::class, 2);
    $this->post($ask, ['email' => 'carlos', 't' => bookingStamp($this->ws)])->assertStatus(422)->assertSee('Escribe un correo válido.');
    $this->post($ask, ['email' => 'carlos@example.com'])->assertStatus(422);
});

it('el enlace pedido va al correo guardado, vale 24 horas y solo le llega a quien le sirve', function () {
    rulesAccount($this->ws);
    ($this->plan)();
    $ask = fn (string $email) => bookingIn($this->ws, fn () => app()->call([new SendRequestedLink($this->ws->id, $email), 'handle']));
    ($this->person)(['email' => 'sinplan@example.com']);

    $ask('sinplan@example.com');
    $ask('nadie@example.com');
    expect($this->fake->dispatched)->toBe([])->and(bookingIn($this->ws, fn () => BookingAccessLink::query()->count()))->toBe(0);

    $ask(' CARLOS@example.com ');
    $sent = $this->fake->dispatched[0];
    $link = bookingIn($this->ws, fn () => BookingAccessLink::query()->sole());
    expect([$sent->contactId, $sent->channel, $sent->to])->toBe([$this->carlos->id, Channel::Email, null])
        ->and($sent->context['html'])->toContain('/reservar/mi/', 'Si no lo pediste, ignora este correo.')
        ->and([$link->created_via, $link->expires_at->toIso8601ZuluString()])->toBe(['page', now()->addHours(24)->toIso8601ZuluString()]);

    // Nadie le llena el correo a otro: tres al día.
    foreach (range(1, 4) as $i) {
        $ask('carlos@example.com');
    }
    expect($this->fake->dispatched)->toHaveCount(3);
});

it('una red no pide enlaces sin fin', function () {
    config(['igr-public.forms.booking_links_per_network_per_day' => 2]);
    ($this->plan)();
    $ask = fn (string $ip) => $this->call('POST', "{$this->base}/mi-enlace", ['email' => 'carlos@example.com', 't' => bookingStamp($this->ws)], [], [], ['REMOTE_ADDR' => $ip]);

    $ask('181.50.1.1')->assertStatus(303);
    $ask('181.50.1.1')->assertStatus(303);
    $ask('181.50.1.1')->assertStatus(429)->assertHeader('Retry-After');
    $ask('181.50.1.2')->assertStatus(303);
    Queue::assertPushed(SendRequestedLink::class, 3);
});

it('sin servicios para cualquiera, la página ofrece pedir el enlace', function () {
    bookingIn($this->ws, fn () => $this->public->update(['on_page' => false]));
    $this->get($this->base)->assertNotFound();
    ($this->plan)();
    $this->get($this->base)->assertOk()->assertSee('Pide tu enlace para agendar')->assertDontSee('Soporte de tu plan');
});

it('al enviarlo aparta la hora y lleva a pagar; si el pago no abre, se queda con sus datos', function () {
    rulesAccount($this->ws);
    ($this->paid)(['hold_minutes' => 180, 'min_notice_hours' => 0]);
    $down = true;
    Http::fake(['api.mercadopago.com/*' => function () use (&$down) {
        return $down ? Http::response(['message' => 'error'], 500) : Http::response(['id' => 'pref-1', 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=pref-1'], 201);
    }]);

    // Una hora que empieza antes de que se acabe el tiempo para pagar no se ofrece: son las 7:00 y hay 3 horas.
    $this->get("{$this->base}/horas?dia=2026-11-30")->assertOk()->assertDontSee('9:45 am')->assertDontSee('10:00 am')->assertSee('10:15 am');

    $this->post("{$this->base}/horas", ($this->form)())->assertStatus(503)->assertSee('No pudimos abrir el pago')->assertSee('Ana Ruiz');
    $down = false;
    $to = (string) $this->post("{$this->base}/horas", ($this->form)())->assertStatus(303)->headers->get('Location');
    $hold = bookingIn($this->ws, fn () => BookingHold::query()->live()->sole());
    expect($to)->toEndWith('/cita/'.$hold->manage_token)->and($hold->channel)->toBe('page')->and(($this->count)())->toBe(0);

    // Dos a la vez desde la misma red; la tercera persona, no.
    $this->post("{$this->base}/horas", ($this->form)(['phone' => '300 999 0001', 'start' => '2026-12-01T14:00:00Z']))->assertStatus(303);
    $this->post("{$this->base}/horas", ($this->form)(['phone' => '300 999 0002', 'start' => '2026-12-02T14:00:00Z']))->assertStatus(429)->assertSee('Escríbenos para agendar.');
});

it('con varias reservas a la vez pide intentarlo de nuevo', function () {
    app()->bind(BookAppointment::class, fn () => throw new BookingBusy);
    $this->post("{$this->base}/valoracion", ($this->form)())->assertStatus(409)->assertSee('Hay varias reservas a la vez. Inténtalo de nuevo.')->assertSee('Ana Ruiz');
});

it('tras dos horas apartadas a la vez o tres sin pagar en un día, pide que escriban', function () {
    rulesAccount($this->ws);
    ($this->paid)();
    $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '181.50.9.9']);
    $holds = [accessHold($this), accessHold($this)];
    $post = fn (array $more = [], string $ip = '181.50.9.9') => $this->call('POST', "{$this->base}/horas", ($this->form)($more), [], [], ['REMOTE_ADDR' => $ip]);
    bookingIn($this->ws, fn () => array_map(fn ($h) => app(UnpaidHolds::class)->remember($this->ws, $request, $h), $holds));

    $post()->assertStatus(429)->assertSee('Escríbenos para agendar.');
    // En la caché no queda la dirección: solo su huella y los apartados.
    bookingIn($this->ws, fn () => BookingHold::query()->update(['status' => 'expired', 'held_until' => now()->subHour()]));
    bookingIn($this->ws, function () use ($request) {
        expect(app(UnpaidHolds::class)->networkBlocked($this->ws, $request))->toBeFalse();
        app(UnpaidHolds::class)->remember($this->ws, $request, accessHold($this, 'expired', ['held_until' => now()->subMinutes(5)]));
        expect(app(UnpaidHolds::class)->networkBlocked($this->ws, $request))->toBeTrue()
            ->and(app(UnpaidHolds::class)->personBlocked($this->carlos))->toBeTrue();
    });
    // La persona con tres sin pagar tampoco desde otra red, y sin decirle por qué a quien escribió su número.
    $post(['phone' => '300 555 4567'], '181.50.8.8')->assertStatus(422)->assertSee('No pudimos agendar con esos datos');
    $this->travel(25)->hours();
    expect(bookingIn($this->ws, fn () => app(UnpaidHolds::class)->personBlocked($this->carlos)))->toBeFalse();
});

it('el enlace personal no se cambia por uno rastreado', function () {
    $url = 'https://growth.test/p/pk_live_abc/reservar/mi/'.str_repeat('Ab12', 10);
    bookingIn($this->ws, function () use ($url) {
        $links = new LinkRewriter($this->ws->id, strtoupper((string) Str::ulid()), $this->carlos->id);
        expect($links->text("Tu enlace: {$url}\nEs solo para ti."))->toContain($url)
            ->and($links->html('<a href="'.$url.'">Agendar</a>'))->toContain($url)
            ->and($links->text('Otro: https://growth.test/p/pk_live_abc/reservar'))->toContain('/c/');
    });
    expect(json_encode(DB::table('tracked_links')->get()))->not->toContain('/reservar/mi/');
});
