<?php

use App\Analytics\Ch;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Measurement\AdVisits\AdTouch;
use App\Domain\Measurement\AdVisits\AppointmentOrigin;
use App\Domain\Measurement\AdVisits\BookedVisits;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AdVisitsFixtures;

/*
 * De qué anuncio vino una cita (0.94.0, docs/diseno/para-la-agencia.md §4): el último anuncio que trajo a esa persona antes de
 * agendar y dentro de la ventana de atribución, sea el chat que abrió, el formulario del anuncio o la visita a la web.
 */

uses(AdVisitsFixtures::class);

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    $this->useIngestInfrastructure();
    $this->ws = $this->workspaceFor($this->userWith2fa());
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
    $this->ana = $this->visitContact($this->ws, 'Ana');
    // Cita → «red · campaña · anuncio · cómo llegó» de las que se agendaron en el año.
    $this->origins = fn (): array => app(CurrentWorkspace::class)->run($this->ws, function () {
        $visits = app(BookedVisits::class)->between($this->ws, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::now()->addHour());

        return array_map(fn (?AdTouch $t) => $t === null ? null : implode(' · ', [$t->platform, $t->campaign ?? '-', $t->ad ?? '-', $t->via]), app(AppointmentOrigin::class)->handle($this->ws, $visits));
    });
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('es el chat que la persona abrió desde un anuncio antes de agendar', function () {
    $this->adChat($this->ana, 'AD1', '2026-12-10 14:00:00');
    $a = $this->visit($this->ana, '2026-12-10 14:20:00');
    $solo = $this->visit($this->visitContact($this->ws, 'Beto'), '2026-12-10 14:20:00');

    expect(($this->origins)())->toBe([$a->id => 'meta · - · AD1 · chat', $solo->id => null]);
});

it('con dos anuncios el mismo día cuenta el último, y uno de después de agendar no cuenta', function () {
    $this->adChat($this->ana, 'AD1', '2026-12-10 09:00:00');
    $this->adChat($this->ana, 'AD2', '2026-12-10 11:00:00');
    $a = $this->visit($this->ana, '2026-12-10 11:00:00'); // en el mismo segundo que el segundo
    $this->adChat($this->ana, 'AD3', '2026-12-10 11:00:01');

    expect(($this->origins)())->toBe([$a->id => 'meta · - · AD2 · chat']);
});

it('solo cuenta dentro de la ventana de atribución que eligió el negocio', function () {
    $this->adChat($this->ana, 'AD1', '2026-12-01 14:00:00');
    $a = $this->visit($this->ana, '2026-12-07 14:00:00');
    expect(($this->origins)())->toBe([$a->id => null]);

    $this->ws->forceFill(['settings' => ['attribution' => ['click_days' => 7]]])->save();
    expect(($this->origins)())->toBe([$a->id => 'meta · - · AD1 · chat']);
});

it('cuenta el formulario del anuncio, menos los de prueba y los que alguien llenó sin un anuncio', function () {
    $people = collect(['google', 'linkedin', 'meta', 'prueba', 'organico'])->mapWithKeys(fn ($n) => [$n => $this->visitContact($this->ws, $n)]);
    $this->adForm($people['google'], 'google', '9001', null, '2026-12-10 10:00:00');
    $this->adForm($people['linkedin'], 'linkedin', '7001', '55', '2026-12-10 10:00:00');
    $this->adForm($people['meta'], 'meta', 'C1', 'AD1', '2026-12-10 10:00:00');
    $this->adForm($people['prueba'], 'meta', 'C1', 'AD1', '2026-12-10 10:00:00', ['is_test' => true]);
    $this->adForm($people['organico'], 'meta', null, null, '2026-12-10 10:00:00');
    $ids = $people->map(fn ($c) => $this->visit($c, '2026-12-11 10:00:00')->id);

    expect(($this->origins)())->toBe([
        $ids['google'] => 'google · 9001 · - · form', $ids['linkedin'] => 'linkedin · 7001 · 55 · form', $ids['meta'] => 'meta · C1 · AD1 · form',
        $ids['prueba'] => null, $ids['organico'] => null,
    ]);
});

it('cuenta la visita a la web de un anuncio desde que se sabe de quién es, y solo las pagadas', function () {
    $beto = $this->visitContact($this->ws, 'Beto');
    $caro = $this->visitContact($this->ws, 'Caro');
    $this->adVisit($this->ws, 'anon-ana', 'paid_google', 'Limpieza Bogotá', '2026-12-10 10:00:00');
    $this->adVisit($this->ws, 'anon-ana', 'organic_search', '', '2026-12-10 12:00:00');
    $this->knownAs($this->ws, 'anon-ana', $this->ana, '2026-12-10 13:00:00');
    $this->adVisit($this->ws, 'anon-beto', 'paid_tiktok', '', '2026-12-10 10:00:00', $beto->id);
    $this->adVisit($this->ws, 'anon-nadie', 'paid_meta', 'Promo', '2026-12-10 10:00:00');
    $ids = array_map(fn ($c) => $this->visit($c, '2026-12-10 13:00:00')->id, [$this->ana, $beto, $caro]);

    expect(($this->origins)())->toBe([$ids[0] => 'google · Limpieza Bogotá · - · web', $ids[1] => 'tiktok · - · - · web', $ids[2] => null]);
});

it('cuenta la visita que todavía no termina: agendó en la misma visita del anuncio', function () {
    app(Ch::class)->insert('events', [[
        'workspace_id' => $this->ws->ch_id, 'site_id' => 1, 'event_id' => (string) Str::uuid7(), 'event' => 'page.viewed',
        'occurred_at' => '2026-12-15 14:40:00.000', 'received_at' => '2026-12-15 14:40:00.000', 'source_type' => 'browser', 'anonymous_id' => 'anon-ana', 'session_id' => 's1',
        'contact_id' => '', 'channel' => 'paid_meta', 'utm_campaign' => 'C1', 'revenue' => '0', 'properties' => new stdClass,
    ]]);
    $this->knownAs($this->ws, 'anon-ana', $this->ana, '2026-12-15 14:50:00');
    $a = $this->visit($this->ana, '2026-12-15 14:50:00');

    expect(($this->origins)())->toBe([$a->id => 'meta · C1 · - · web']);
});

it('una persona unida de dos perfiles cuenta con lo que trajo cualquiera de los dos', function () {
    $otra = $this->visitContact($this->ws, 'Ana M');
    $this->adVisit($this->ws, 'anon-otra', 'paid_google', 'Marca', '2026-12-09 10:00:00', $otra->id);
    $this->adChat($otra, 'AD1', '2026-12-01 14:00:00');
    $web = $this->visit($this->ana, '2026-12-10 13:00:00');
    $chat = $this->visit($this->ana, '2026-12-02 13:00:00');
    expect(($this->origins)())->toBe([$chat->id => null, $web->id => null]);

    app(CurrentWorkspace::class)->run($this->ws, fn () => app(MergeContacts::class)->handle($this->ana, $otra, 'manual'));
    expect(($this->origins)())->toBe([$chat->id => 'meta · - · AD1 · chat', $web->id => 'google · Marca · - · web']);
});

it('alguien que ya era cliente cuenta en el anuncio que lo trajo de vuelta, y sin uno nuevo, en ninguno', function () {
    $this->adChat($this->ana, 'AD1', '2026-10-01 14:00:00');
    $primera = $this->visit($this->ana, '2026-10-01 15:00:00', ['status' => 'completed']);
    $control = $this->visit($this->ana, '2026-11-01 15:00:00', ['status' => 'completed']);
    $this->adChat($this->ana, 'AD2', '2026-12-01 14:00:00');
    $vuelve = $this->visit($this->ana, '2026-12-02 15:00:00');

    expect(($this->origins)())->toBe([$primera->id => 'meta · - · AD1 · chat', $control->id => null, $vuelve->id => 'meta · - · AD2 · chat']);
});

it('la que agendó el equipo desde el chat y la reprogramada siguen siendo del mismo anuncio, una sola vez', function () {
    $this->adChat($this->ana, 'AD1', '2026-12-10 14:00:00');
    $equipo = $this->visit($this->ana, '2026-12-10 16:00:00', ['channel' => 'inbox', 'status' => 'rescheduled'], '2026-12-30 15:00:00');

    expect(($this->origins)())->toBe([$equipo->id => 'meta · - · AD1 · chat']);
});

it('todas las citas de un paquete son del anuncio que trajo la compra', function () {
    $this->adChat($this->ana, 'AD1', '2025-12-20 14:00:00');
    $purchase = strtoupper((string) Str::ulid());
    DB::table('package_purchases')->insert(['id' => $purchase, 'workspace_id' => $this->ws->id, 'package_id' => 'PK', 'contact_id' => $this->ana->id, 'name' => '5 sesiones', 'service_ids' => '[]',
        'sessions' => 5, 'price' => 500000, 'currency' => 'COP', 'via' => 'inbox', 'status' => 'active', 'paid_at' => '2025-12-28 10:00:00', 'created_at' => '2025-12-21 10:00:00', 'updated_at' => now()]);
    $package = ['package_purchase_id' => $purchase, 'payment_status' => 'package'];
    $primera = $this->visit($this->ana, '2026-02-01 10:00:00', $package);
    // Un anuncio que vio después de comprar no se queda con las sesiones que ya tenía.
    $this->adChat($this->ana, 'AD2', '2026-05-01 10:00:00');
    $segunda = $this->visit($this->ana, '2026-05-02 10:00:00', $package);

    expect(($this->origins)())->toBe([$primera->id => 'meta · - · AD1 · chat', $segunda->id => 'meta · - · AD1 · chat']);
});

it('cancelada y vuelta a agendar es del anuncio que trajo la primera, salvo que otro la haya traído de nuevo', function () {
    $this->adChat($this->ana, 'AD1', '2026-10-01 14:00:00');
    $this->visit($this->ana, '2026-10-01 15:00:00', ['status' => 'cancelled']);
    $otra = $this->visit($this->ana, '2026-10-12 15:00:00', ['status' => 'cancelled']); // también la canceló
    $tercera = $this->visit($this->ana, '2026-10-20 15:00:00');
    $tarde = $this->visit($this->ana, '2026-12-14 15:00:00');
    $beto = $this->visitContact($this->ws, 'Beto');
    $this->adChat($beto, 'AD1', '2026-10-01 14:00:00');
    $this->visit($beto, '2026-10-01 15:00:00', ['status' => 'cancelled']);
    $this->adChat($beto, 'AD2', '2026-10-10 14:00:00');
    $nueva = $this->visit($beto, '2026-10-10 15:00:00');

    $origins = ($this->origins)();
    expect($origins[$otra->id])->toBe('meta · - · AD1 · chat')
        ->and($origins[$tercera->id])->toBe('meta · - · AD1 · chat')
        ->and($origins[$tarde->id])->toBeNull() // casi dos meses después ya es otra historia
        ->and($origins[$nueva->id])->toBe('meta · - · AD2 · chat');
});

it('cuenta el clic que traía el enlace de la página de reservas, también si apartó la hora y pagó después', function () {
    $a = $this->visit($this->ana, '2026-12-10 13:00:00');
    $lead = fn (string $ref, string $contact, array $source, string $at) => DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $contact,
        'origin' => 'booking', 'origin_ref' => $ref, 'source' => json_encode($source), 'created_at' => $at, 'updated_at' => $at]);
    // El lead nace un instante después de su cita, y el clic es de antes.
    $lead('ap_'.$a->id, $this->ana->id, ['channel' => 'booking_page', 'gclid' => 'Cj0', 'utm_campaign' => 'Marca'], '2026-12-10 13:00:03');

    $beto = $this->visitContact($this->ws, 'Beto');
    $hold = strtoupper((string) Str::ulid());
    DB::table('booking_holds')->insert(['id' => $hold, 'workspace_id' => $this->ws->id, 'contact_id' => $beto->id, 'service_id' => $this->visitService($this->ws)->id, 'starts_at' => '2026-12-20 10:00:00',
        'ends_at' => '2026-12-20 10:30:00', 'status' => 'booked', 'channel' => 'page', 'price' => 50000, 'currency' => 'COP', 'pay_until' => '2026-12-09 12:00:00', 'held_until' => '2026-12-09 12:00:00',
        'source' => json_encode(['channel' => 'booking_page', 'utm_source' => 'facebook', 'utm_medium' => 'cpc', 'utm_campaign' => 'C1']), 'created_at' => '2026-12-09 10:00:00', 'updated_at' => now()]);
    $this->adChat($beto, 'AD9', '2026-12-09 18:00:00'); // tocó otro anuncio mientras pagaba: ya había apartado
    $paid = $this->visit($beto, '2026-12-10 09:00:00', ['id' => $hold, 'payment_status' => 'paid', 'payment_link_id' => 'PL', 'price' => 50000, 'currency' => 'COP']);

    // Un lead que ya venía de antes no dice nada de esta cita.
    $caro = $this->visitContact($this->ws, 'Caro');
    $lead('ap_otra', $caro->id, ['channel' => 'booking_page', 'gclid' => 'viejo'], '2026-08-01 10:00:00');
    $sin = $this->visit($caro, '2026-12-10 13:00:00');

    expect(($this->origins)())->toBe([$paid->id => 'meta · C1 · - · web', $a->id => 'google · Marca · - · web', $sin->id => null]);
});

it('lee lo que trajo a cada persona en pocas consultas, sean diez citas o cien', function () {
    $count = function (int $people): int {
        foreach (range(1, $people) as $i) {
            $c = $this->visitContact($this->ws, "P{$i}");
            $this->adChat($c, 'AD1', '2026-12-10 14:00:00');
            $this->visit($c, '2026-12-10 15:00:00');
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->origins)();

        return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
    };
    $few = $count(5);
    expect($count(40))->toBe($few)->and($few)->toBeLessThan(10);
});
