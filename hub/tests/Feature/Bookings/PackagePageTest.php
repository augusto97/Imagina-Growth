<?php

use App\Domain\Bookings\Access\BookingAccessLinks;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\ApplyPackagePayment;
use App\Domain\Bookings\Packages\PackagePageLink;
use App\Domain\Bookings\Support\BookingPagePreview;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/PackageFixtures.php';

/*
 * Los paquetes en la página de reservas (0.83.0, docs/diseno/paquetes-sesiones.md §3.1): verlos, comprarlos, volver de pagar y, con el
 * enlace personal, usarlos. Sin paquetes la página queda como siempre, y lo que alguien escribe nunca dice qué tiene otra persona.
 */

beforeEach(function () {
    config(['app.url' => 'https://growth.example.test']); // la pasarela solo vuelve a una dirección https
    packageSetup($this);
    $this->page = '/p/'.BookingSettings::publicKey($this->ws);
    $this->buy = "{$this->page}/reservar/paquete/{$this->package->publicId()}";
    $this->form = fn (array $more = []) => $more + ['name' => 'Rosa Gil', 'phone' => '300 999 1122', 'email' => 'rosa@example.com', 'client_id' => (string) Str::uuid(), 't' => bookingStamp($this->ws)];
});

/** El enlace personal de Ana, como camino de la página. */
function ppMine($test, ?Contact $contact = null): string
{
    return bookingIn($test->ws, fn () => (string) parse_url(app(BookingAccessLinks::class)->create($test->ws, $contact ?? $test->ana, 'chat')['url'], PHP_URL_PATH));
}

/** @return list<PackagePurchase> */
function ppPurchases($test): array
{
    return bookingIn($test->ws, fn () => PackagePurchase::query()->orderBy('created_at')->orderBy('id')->get()->all());
}

function ppPath(TestResponse $r): string
{
    return (string) parse_url((string) $r->headers->get('Location'), PHP_URL_PATH);
}

/** El número principal es de un WhatsApp no oficial: se le puede escribir primero a la gente. */
function ppUnofficial($test): void
{
    bookingIn($test->ws, fn () => ChannelAccount::query()->create(['workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'external_id' => 'zd-1', 'provider' => 'zender', 'display_name' => 'WhatsApp',
        'identity' => '+57 300 0000001', 'config' => ['base_url' => 'https://zender.test', 'secret' => 'x', 'account' => 'x'], 'status' => 'active', 'is_default' => true]));
}

/** Los mensajes que «salen» quedan guardados como los de verdad. */
function ppStoresMessages($test): void
{
    $test->mailer->respondWith(function (OutboundMessage $m) {
        $row = Message::withoutWorkspaceScope()->create(['workspace_id' => $m->workspaceId, 'contact_id' => $m->contactId, 'channel' => $m->channel->value, 'direction' => 'out', 'kind' => $m->kind->value,
            'provider' => 'test', 'source_type' => $m->sourceType, 'source_id' => $m->sourceId, 'idempotency_key' => $m->idempotencyKey, 'status' => 'sent', 'payload' => [], 'queued_at' => now()]);

        return DispatchResult::queued($row->id);
    });
}

it('sin paquetes, la página y el enlace personal no dicen nada de ellos', function () {
    bookingIn($this->ws, fn () => BookingPackage::query()->delete());
    bookingService($this->ws, ['name' => 'Valoración', 'slug' => 'valoracion']);
    foreach (["{$this->page}/reservar", "{$this->page}/reservar/clase-de-yoga", "{$this->page}/reservar/clase-de-yoga?hora=".$this->at->utc()->toIso8601ZuluString(), ppMine($this)] as $url) {
        $html = $this->get($url)->assertOk()->getContent();
        // Los estilos y los comentarios son fijos: solo importa lo que se ve.
        $seen = strip_tags(preg_replace('#<style>.*?</style>#s', '', $html));
        expect(mb_stripos($seen, 'paquete'))->toBeFalse($url)->and(str_contains($html, 'class="pack"'))->toBeFalse($url);
    }
    $this->get($this->buy)->assertNotFound();
});

it('en pausa, solo por el chat, sin cobros o con la página apagada no se vende, y se ve igual que uno que no existe', function () {
    $missing = $this->get("{$this->page}/reservar/paquete/pkg_".strtoupper((string) Str::ulid()))->assertNotFound()->getContent();
    $gone = function () use ($missing) {
        $this->get("{$this->page}/reservar")->assertDontSee('10 clases de yoga');
        expect($this->get($this->buy)->assertNotFound()->getContent())->toBe($missing);
        $this->post($this->buy, ($this->form)())->assertNotFound();
    };
    $this->package->forceFill(['active' => false])->save();
    $gone();
    $this->package->forceFill(['active' => true, 'on_page' => false])->save();
    $gone();
    $this->package->forceFill(['on_page' => true])->save();
    $this->get($this->buy)->assertOk();
    $this->account->forceFill(['status' => 'error'])->save();
    $gone();
    $this->account->forceFill(['status' => 'active'])->save();
    BookingSettings::save($this->ws, ['enabled' => false]);
    expect($this->get($this->buy)->assertNotFound()->getContent())->toBe($missing)->and(ppPurchases($this))->toBe([]);
});

it('los que se venden salen con todo lo que hay que saber, en la lista y en los servicios que incluyen', function () {
    bookingService($this->ws, ['name' => 'Masaje', 'slug' => 'masaje']);
    $this->get("{$this->page}/reservar")->assertOk()->assertSeeInOrder(['¿Qué servicio necesitas?', 'Masaje', 'Paquetes', '10 clases de yoga', '10 sesiones', '$450.000 COP', '$45.000 COP por sesión', 'Ahorras $5.000 COP en cada una',
        'Para: Clase de yoga', 'Sirve 90 días desde que lo pagas.', 'Comprar'])->assertSee($this->buy, false);
    $this->get("{$this->page}/reservar/clase-de-yoga")->assertOk()->assertSee('10 clases de yoga')->assertSee($this->buy, false)->assertDontSee('Para: Clase de yoga');
    $this->get("{$this->page}/reservar/masaje")->assertOk()->assertDontSee('10 clases de yoga');
});

it('con un solo servicio va directo a él, salvo que también se venda un paquete que no lo incluye', function () {
    $this->get("{$this->page}/reservar")->assertOk()->assertSee('Elige el día y la hora')->assertSee('10 clases de yoga')->assertDontSee('Todos los servicios');

    $chat = bookingService($this->ws, ['name' => 'Asesoría', 'slug' => 'asesoria', 'on_page' => false]);
    packageFor($this, ['name' => '4 asesorías', 'sessions' => 4], $chat);
    $this->get("{$this->page}/reservar")->assertOk()->assertSee('¿Qué servicio necesitas?')->assertSee('4 asesorías');
    $this->get("{$this->page}/reservar/clase-de-yoga")->assertOk()->assertSee('Todos los servicios')->assertDontSee('4 asesorías');
});

it('si en la página solo se venden paquetes, salen ellos', function () {
    $this->service->forceFill(['on_page' => false])->save();
    $this->get("{$this->page}/reservar")->assertOk()->assertSee('10 clases de yoga')->assertDontSee('¿Qué servicio necesitas?');
});

it('compra con sus datos, paga y la página lo dice sin mostrar su enlace personal', function () {
    ppStoresMessages($this);
    $this->get($this->buy)->assertOk()->assertSee('10 sesiones')->assertSee('$450.000 COP')->assertSee('Si cancelas con 24 horas o más de anticipación, recuperas la sesión.')->assertSee('Continuar al pago')
        ->assertSee('name="email"', false)->assertHeader('Cache-Control', 'no-store, private');
    $sent = $this->post($this->buy, ($this->form)())->assertStatus(303);
    expect($sent->headers->getCookies())->toBe([]);
    [$p] = ppPurchases($this);
    $page = ppPath($sent);
    expect($page)->toBe("{$this->page}/cita/paquete/".PackagePageLink::token($p))->and([$p->status, $p->via, $p->created_by])->toBe(['pending', 'booking', null])
        // La pasarela vuelve a esa misma página.
        ->and(collect($this->mp->calls)->firstWhere('path', '/checkout/preferences')['body']['back_urls']['success'] ?? null)->toEndWith($page);

    $link = bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($p->payment_link_id));
    $this->get($page)->assertOk()->assertSee('Falta pagar tu paquete')->assertSee('Pagar $450.000 COP')->assertSee($link->url, false)->assertDontSee('Rosa')->assertHeader('Referrer-Policy', 'no-referrer');
    $this->getJson("{$page}/estado")->assertOk()->assertExactJson(['state' => 'pending']);

    paidPay($this, $link);
    $this->getJson("{$page}/estado")->assertExactJson(['state' => 'active']);
    $html = $this->get($page)->assertOk()->assertSee('¡Listo! Ya tienes «10 clases de yoga»')->assertSee('Vence el 4 de abril.')->assertSee('Te mandamos a tu correo el enlace para agendar.')
        ->assertSee('Pide tu enlace para agendar.')->assertDontSee('Agendar la primera')->getContent();
    expect($html)->not->toContain('/reservar/mi/')->and($html)->not->toContain('Rosa')->and($html)->not->toContain('rosa@example.com');

    // El correo sí lleva su enlace personal, que abre la página como ella.
    $mail = collect($this->mailer->dispatched)->first(fn (OutboundMessage $m) => $m->channel->value === 'email' && str_contains((string) $m->context['subject'], 'Ya tienes tu paquete'));
    expect(preg_match('#/reservar/mi/[A-Za-z0-9]{40}#', $mail->context['text'], $m))->toBe(1);
    $this->get($this->page.$m[0])->assertOk()->assertSee('Te quedan 10 de 10.');
});

it('dos toques en «Comprar» son una sola compra; corregir los datos es otra', function () {
    $form = ($this->form)();
    $a = ppPath($this->post($this->buy, $form)->assertStatus(303));
    $b = ppPath($this->post($this->buy, $form)->assertStatus(303));
    expect($a)->toBe($b)->and(ppPurchases($this))->toHaveCount(1)->and($this->mp->created())->toBe(1);

    $c = ppPath($this->post($this->buy, ['phone' => '300 888 7766', 'email' => 'otra@example.com'] + $form)->assertStatus(303));
    expect($c)->not->toBe($a)->and(array_map(fn ($p) => $p->contact_id, ppPurchases($this)))->toHaveCount(2);
});

it('con los datos de otra persona no usa ni dice lo que ella tiene', function () {
    ppStoresMessages($this);
    // Su número ya está en la base: escribirlo encuentra su ficha.
    bookingIn($this->ws, fn () => ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'type' => 'phone_hash', 'value' => BlindIndex::phone($this->ws->id, $this->ana->phone)]));
    packageBought($this); // Ana ya tiene uno
    $hers = packageLink($this); // y otro por pagar
    $stranger = $this->post($this->buy, ($this->form)(['name' => 'Otra Persona', 'phone' => '300 999 0000', 'email' => 'nueva@example.com']))->assertStatus(303);
    $typed = $this->post($this->buy, ($this->form)(['name' => 'Otra Persona', 'phone' => $this->ana->phone, 'email' => 'nueva2@example.com']))->assertStatus(303);

    $theirs = collect(ppPurchases($this))->last();
    expect($theirs->contact_id)->toBe($this->ana->id)->and($theirs->id)->not->toBe($hers->purchase->id) // nunca el enlace que ella ya tenía
        ->and($this->get(ppPath($typed))->assertOk()->getContent())->toBe(str_replace(PackagePageLink::token(ppPurchases($this)[2]), PackagePageLink::token($theirs),
            str_replace(e(bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail(ppPurchases($this)[2]->payment_link_id))->url), e(bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($theirs->payment_link_id))->url),
                $this->get(ppPath($stranger))->assertOk()->getContent())));

    // Ella paga el suyo: la página de quien escribió su número no se entera.
    paidPay($this, $hers->link, '9009');
    $this->getJson(ppPath($typed).'/estado')->assertExactJson(['state' => 'pending']);
    // Y si esa compra se paga, el paquete es de Ana, pero la página no dice a dónde se lo mandamos.
    paidPay($this, bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($theirs->payment_link_id)), '9010');
    $html = $this->get(ppPath($typed))->assertOk()->assertSee('¡Listo!')->assertDontSee('Ana')->getContent();
    expect($html)->not->toContain('/reservar/mi/')->and($html)->not->toContain('ana@');
});

it('el pago se confirma aunque el aviso de la pasarela no llegue', function () {
    $page = ppPath($this->post($this->buy, ($this->form)())->assertStatus(303));
    [$p] = ppPurchases($this);
    $link = bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($p->payment_link_id));

    // Sin haber vuelto de pagar no se le pregunta a la pasarela.
    paidPayment($this, $link);
    $this->getJson("{$page}/estado")->assertExactJson(['state' => 'pending']);
    $this->getJson("{$page}/estado?volvio=1")->assertOk();
    $this->travel(30)->seconds();
    $this->getJson("{$page}/estado?volvio=1")->assertExactJson(['state' => 'active']);
    expect(packageOf($p))->toBe(['active', 10]);

    // También al abrir la página desde la pasarela, sin JavaScript.
    $other = ppPath($this->post($this->buy, ($this->form)(['phone' => '300 111 0000', 'email' => 'eva@example.com']))->assertStatus(303));
    $second = collect(ppPurchases($this))->last();
    paidPayment($this, bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($second->payment_link_id)), '9020');
    $this->get("{$other}?payment_id=9020&status=approved")->assertOk()->assertDontSee('Falta pagar');
    expect(packageOf($second))->toBe(['active', 10]);
});

it('pagado y esperando la cola, en proceso, vencido, devuelto y otra vez en venta', function () {
    $page = ppPath($this->post($this->buy, ($this->form)())->assertStatus(303));
    [$p] = ppPurchases($this);
    $link = bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($p->payment_link_id));
    $link->forceFill(['processing_at' => now()])->save();
    $this->get($page)->assertOk()->assertSee('Tu pago está en proceso')->assertDontSee('Pagar $450.000');
    $link->forceFill(['processing_at' => null, 'status' => 'expired'])->save();
    $this->get($page)->assertOk()->assertSee('Este enlace de pago ya venció')->assertSee('Comprar otra vez')->assertSee($this->buy, false);

    Queue::fake([ApplyPackagePayment::class]);
    $link->forceFill(['status' => 'paid', 'paid_at' => now(), 'paid_amount' => '450000'])->save();
    $this->getJson("{$page}/estado")->assertExactJson(['state' => 'paid']);
    $this->get($page)->assertOk()->assertSee('¡Recibimos tu pago!');
    $link->forceFill(['status' => 'refunded'])->save();
    $this->get($page)->assertOk()->assertSee('Te devolvimos el pago');

    // Si ya no se vende, no lo ofrece.
    $this->package->forceFill(['active' => false])->save();
    $this->get($page)->assertOk()->assertDontSee('Comprar otra vez');
});

it('una clave inventada, cambiada o de otro negocio no abre ninguna compra', function () {
    $token = PackagePageLink::token(packageLink($this)->purchase);
    $this->get("{$this->page}/cita/paquete/{$token}")->assertOk();
    foreach ([substr($token, 0, 63).($token[63] === 'a' ? 'b' : 'a'), substr($token, 0, 26).str_repeat('0', 38), substr($token, 0, 50), strtoupper((string) Str::ulid()).substr($token, 26)] as $bad) {
        $this->get("{$this->page}/cita/paquete/{$bad}")->assertNotFound();
        $this->getJson("{$this->page}/cita/paquete/{$bad}/estado")->assertNotFound();
    }
});

it('un robot no compra nada, y los topes por red y por persona se respetan', function () {
    $this->post($this->buy, ($this->form)(['website' => 'http://spam']))->assertRedirectContains($this->buy);
    $this->post($this->buy, ($this->form)(['t' => null]))->assertStatus(422)->assertSee('La página estuvo abierta mucho tiempo');
    $this->post($this->buy, ($this->form)(['client_id' => 'x']))->assertStatus(422);
    $this->post($this->buy, ($this->form)(['phone' => '12', 'email' => '']))->assertStatus(422);
    $this->post($this->buy, ($this->form)(['name' => '', 'email' => 'x']))->assertStatus(422)->assertSee('Revisa los campos marcados.');
    expect(ppPurchases($this))->toBe([])->and($this->mp->created())->toBe(0);

    foreach (range(1, 3) as $i) {
        $this->post($this->buy, ($this->form)())->assertStatus(303);
    }
    $this->post($this->buy, ($this->form)())->assertStatus(422)->assertSee('No pudimos abrir el pago con esos datos.')->assertDontSee('compras');
    // Otra persona de la misma red sí puede, hasta el tope del día.
    $this->travel(2)->minutes();
    config(['igr-public.forms.packages_per_network_per_day' => 4]);
    $this->post($this->buy, ($this->form)(['phone' => '300 222 3344', 'email' => 'luz@example.com']))->assertStatus(303);
    $this->post($this->buy, ($this->form)(['phone' => '300 222 5566', 'email' => 'sol@example.com']))->assertStatus(429)->assertHeader('Retry-After');
    expect(ppPurchases($this))->toHaveCount(4);
});

it('si la pasarela falla, no queda ninguna compra y se dice', function () {
    $this->mp->down = true;
    $this->post($this->buy, ($this->form)())->assertStatus(503)->assertSee('No pudimos abrir el pago. Inténtalo de nuevo');
    expect(ppPurchases($this))->toBe([]);
});

it('con su enlace personal compra sin escribir sus datos y al pagar va directo a agendar', function () {
    $mine = ppMine($this);
    $this->get($mine)->assertOk()->assertSee("{$mine}/paquete/{$this->package->publicId()}", false)->assertDontSee('Te quedan');
    $buy = "{$mine}/paquete/{$this->package->publicId()}";
    $this->get($buy)->assertOk()->assertSee('El paquete queda a nombre de Ana')->assertDontSee('name="phone"', false);
    $sent = $this->post($buy, ['client_id' => (string) Str::uuid(), 't' => bookingStamp($this->ws)])->assertStatus(303);
    $page = ppPath($sent);
    [$cookie] = $sent->headers->getCookies();
    [$p] = ppPurchases($this);
    expect($p->contact_id)->toBe($this->ana->id)->and($cookie->isHttpOnly())->toBeTrue()->and($cookie->getSameSite())->toBe('lax')->and($cookie->getPath())->toBe("{$this->page}/cita/paquete")
        ->and($cookie->getValue())->not->toContain(basename($mine))
        // Su enlace personal no va a la pasarela.
        ->and(json_encode($this->mp->calls))->not->toContain(basename($mine));

    // Comprar otra vez lleva al mismo enlace: aquí sí sabemos quién es.
    expect(ppPath($this->post($buy, ['client_id' => (string) Str::uuid(), 't' => bookingStamp($this->ws)])->assertStatus(303)))->toBe($page)->and($this->mp->created())->toBe(1);

    paidPay($this, bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($p->payment_link_id)));
    $this->travel(30)->seconds();
    $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())->get($page)->assertOk()->assertSee('Agendar la primera')->assertSee("{$mine}/clase-de-yoga", false);
    // La misma dirección en otro navegador (la pasarela, quien le ayudó a pagar) no muestra nada suyo.
    $this->unencryptedCookies = [];
    $this->get($page)->assertOk()->assertSee('¡Listo!')->assertDontSee('Agendar la primera')->assertDontSee('/reservar/mi/', false);
});

it('el enlace de pago que empezó alguien con el número de ella no se le da a ella ni al equipo', function () {
    bookingIn($this->ws, fn () => ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'type' => 'phone_hash', 'value' => BlindIndex::phone($this->ws->id, $this->ana->phone)]));
    $typed = ppPath($this->post($this->buy, ($this->form)(['name' => 'Otra Persona', 'phone' => $this->ana->phone]))->assertStatus(303));
    $team = packageLink($this); // si compartieran enlace, quien escribió su número vería cuándo lo paga
    $hers = ppPath($this->post(ppMine($this)."/paquete/{$this->package->publicId()}", ['client_id' => (string) Str::uuid(), 't' => bookingStamp($this->ws)])->assertStatus(303));
    expect($team->created)->toBeTrue()->and($hers)->not->toBe($typed)->and($hers)->toEndWith(PackagePageLink::token($team->purchase))->and(ppPurchases($this))->toHaveCount(2);
});

it('un pago en proceso no se cobra otra vez a quien entró con su enlace', function () {
    $sale = packageLink($this);
    $sale->link->forceFill(['processing_at' => now()])->save();
    $this->post(ppMine($this)."/paquete/{$this->package->publicId()}", ['client_id' => (string) Str::uuid(), 't' => bookingStamp($this->ws)])->assertStatus(409)->assertSee('Ya tienes un pago en proceso por este paquete');
    // Con sus datos escritos no se dice.
    $this->post($this->buy, ($this->form)(['phone' => $this->ana->phone]))->assertStatus(303);
});

it('el enlace personal muestra sus paquetes y los servicios que cubren', function () {
    packageBought($this);
    $mine = ppMine($this);
    $this->get($mine)->assertOk()->assertSeeInOrder(['10 clases de yoga', 'Te quedan 10 de 10.', 'Vence el 4 de abril.', 'Agendar'])->assertSee('Con tu paquete')->assertSee("{$mine}/clase-de-yoga", false);

    // De varios servicios: a la lista, donde cada uno que cubre lo dice.
    $massage = bookingService($this->ws, ['name' => 'Masaje', 'slug' => 'masaje']);
    bookingService($this->ws, ['name' => 'Asesoría', 'slug' => 'asesoria']);
    $both = bookingIn($this->ws, fn () => BookingPackage::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Bienestar', 'service_ids' => [$this->service->id, $massage->id], 'sessions' => 5, 'price' => '200000']));
    packageManual($this, [], $both);
    $html = $this->get($mine)->assertOk()->assertSee('Bienestar')->assertSee('Te quedan 5 de 5.')->assertSee('href="#pane-title"', false)->getContent();
    expect(substr_count($html, 'Con tu paquete'))->toBe(2);

    // En el servicio, lo que le queda; sin escribir sus datos ni pagar.
    $this->get("{$mine}/clase-de-yoga")->assertOk()->assertSee('Te quedan 10 de 10. Vence el 4 de abril.');
    $this->get("{$mine}/clase-de-yoga?hora=".$this->at->utc()->toIso8601ZuluString())->assertOk()->assertSee('Usas una sesión de tu paquete.')->assertSee('Agendar cita');
    // Luis no ve los de Ana.
    $this->get(ppMine($this, $this->luis))->assertOk()->assertDontSee('Te quedan')->assertDontSee('Con tu paquete');
});

it('la pista «¿Tienes un paquete?» sale solo si alguien tiene uno por usar', function () {
    $this->get("{$this->page}/reservar/clase-de-yoga")->assertOk()->assertDontSee('¿Tienes un paquete?');
    $p = packageManual($this);
    $this->get("{$this->page}/reservar/clase-de-yoga")->assertOk()->assertSee('¿Tienes un paquete?')->assertSee('/reservar/mi-enlace', false)->assertDontSee('¿Ya eres cliente?');
    $this->get("{$this->page}/reservar/mi-enlace")->assertOk()->assertSee('Si tienes un paquete, citas incluidas');
    $this->get(ppMine($this))->assertOk()->assertDontSee('¿Tienes un paquete?');
    $p->forceFill(['status' => 'used', 'remaining' => 0])->save();
    $this->get("{$this->page}/reservar/clase-de-yoga")->assertOk()->assertDontSee('¿Tienes un paquete?');
});

it('no ofrece fechas después de que vence su paquete y dice hasta cuándo sirve', function () {
    $p = packageManual($this, ['expiresOn' => CarbonImmutable::parse('2027-01-07')]);
    $mine = ppMine($this).'/clase-de-yoga';
    $html = $this->get($mine)->assertOk()->assertSee('dia=2027-01-07', false)->getContent();
    expect($html)->not->toContain('dia=2027-01-08')->and($html)->not->toContain('mes=2027-02');
    $this->get("{$mine}?hora=2027-01-08T15:00:00Z")->assertOk()->assertSee('Tu paquete vence el 7 de enero. Elige una fecha antes.')->assertDontSee('Agendar cita');
    // Quien paga suelta sigue viendo todas.
    $this->get("{$this->page}/reservar/clase-de-yoga")->assertOk()->assertSee('dia=2027-01-08', false);

    // Hoy vence y ya cerraron: no queda ninguna.
    $this->travelTo(CarbonImmutable::parse('2027-01-07 18:00', 'America/Bogota'));
    $this->get($mine)->assertOk()->assertSee('Tu paquete vence el 7 de enero y no hay horarios libres antes.')->assertDontSee('No hay horarios libres este mes');

    // Si el negocio deja agendar después, salen todas.
    $p->forceFill(['book_after_expiry' => true])->save();
    $this->get($mine)->assertOk()->assertSee('dia=2027-01-08', false);
});

it('la página de una cita del paquete dice que va con él, no lo que vale el servicio', function () {
    packageManual($this);
    $a = packageAppointment($this, packageBook($this));
    $page = "{$this->page}/cita/{$a->manage_token}";
    $this->get($page)->assertOk()->assertSee('Con tu paquete')->assertSee('Es la 1 de 10 de tu paquete.')->assertDontSee('class="price">$', false);
    // La misma cita, si se hubiera cobrado o agendado sin costo.
    $a->forceFill(['payment_status' => 'waived', 'package_purchase_id' => null])->save();
    $this->get($page)->assertOk()->assertDontSee('Con tu paquete')->assertDontSee('class="price"', false);
    $a->forceFill(['payment_status' => null])->save();
    $this->get($page)->assertOk()->assertSee('class="price">$', false);
});

it('tampoco deja mover una cita del paquete más allá, ni la ofrece', function () {
    packageManual($this, ['expiresOn' => CarbonImmutable::parse('2027-01-07')]);
    $a = packageAppointment($this, packageBook($this));
    $page = "{$this->page}/cita/{$a->manage_token}?reprogramar=1";
    $html = $this->get($page)->assertOk()->assertSee('dia=2027-01-07', false)->getContent();
    expect($html)->not->toContain('dia=2027-01-08');
    $this->get("{$page}&hora=2027-01-08T15:00:00Z")->assertOk()->assertSee('Tu paquete vence el 7 de enero. Elige una fecha antes.');
});

it('le escribe por WhatsApp cuando el negocio puede hacerlo primero, y la página lo dice solo si escribió su número', function () {
    ppUnofficial($this);
    ppStoresMessages($this);
    // Con WhatsApp no oficial el correo es opcional.
    $page = ppPath($this->post($this->buy, ($this->form)(['email' => '']))->assertStatus(303));
    [$p] = ppPurchases($this);
    paidPay($this, bookingIn($this->ws, fn () => PaymentLink::query()->findOrFail($p->payment_link_id)));
    $sent = collect($this->mailer->dispatched)->filter(fn (OutboundMessage $m) => str_contains((string) $m->idempotencyKey, ':bought'));
    expect($sent)->toHaveCount(1)->and($sent->first()->channel->value)->toBe('whatsapp')->and($sent->first()->context['text'])->toContain('Listo, ya tienes «10 clases de yoga». Recibimos tu pago de $450.000. Vence el 4 de abril. Agenda la primera aquí: ')
        ->toContain('/reservar/mi/');
    $this->get($page)->assertOk()->assertSee('Te mandamos por WhatsApp tu enlace para agendar.');
});

it('la vista previa del panel muestra los paquetes sin dejar comprar', function () {
    $token = BookingPagePreview::put($this->ws, BookingSettings::for($this->ws));
    $this->get("{$this->page}/reservar?vista={$token}")->assertOk()->assertSee('10 clases de yoga')->assertSee("vista={$token}", false);
    $this->get("{$this->buy}?vista={$token}")->assertOk()->assertSee('Vista previa')->assertSee('disabled', false);
});
