<?php

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Measurement\AdVisits\AdVisitsConclusion;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Queries\AdVisitsReport;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Money\ExchangeRates;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdVisitsFixtures;
use Tests\Support\MeasurementFixtures;

/*
 * Del anuncio a la persona que llegó (0.94.0, docs/diseno/para-la-agencia.md §4): por campaña y por anuncio de cada red, el gasto, las
 * citas que se agendaron, cuántas personas llegaron y cuánto costó cada una. La suma de las filas es el total de las citas del periodo.
 */

uses(AdVisitsFixtures::class, MeasurementFixtures::class);

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
    $this->visitService($this->ws);
    $this->api = fn (string $query = '', $as = null) => $this->actingAs($as ?? $this->owner)->getJson("/api/w/{$this->ws->publicId()}/measurement/ad-visits".$query);
    // `$n` personas que llegaron por ese anuncio, agendaron el 1 de diciembre y quedaron en ese estado.
    $this->from = function (string $ad, int $n, array $over = [], string $day = '2026-12-01'): array {
        return array_map(function (int $i) use ($ad, $over, $day) {
            $c = $this->visitContact($this->ws, "{$ad}-{$i}");
            $this->adChat($c, $ad, "{$day} 14:00:00");

            return $this->visit($c, "{$day} 15:00:00", $over + ['status' => 'completed']);
        }, range(1, $n));
    };
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('la suma de las filas es el total: cada cita está una sola vez, en un anuncio o en las que no se sabe', function () {
    $this->coveredMeta($this->ws);
    $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración gratis', 'AD1', 90000);
    $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración gratis', 'AD2', 60000);
    $this->adSpend($this->ws, '2026-12-01', 'C2', 'Promo enero', 'AD3', 30000);
    $this->adSpend($this->ws, '2026-12-01', '9001', 'Búsqueda Bogotá', null, 50000, ['platform' => 'google']);

    ($this->from)('AD1', 3);
    [$missed] = ($this->from)('AD1', 1, ['status' => 'no_show']);
    $this->saidMissed($missed);
    ($this->from)('AD2', 1, ['status' => 'confirmed']); // el 3 de diciembre ya pasó y nadie dijo nada
    ($this->from)('AD2', 1, ['status' => 'no_show']); // la marcó la app sola
    ($this->from)('AD2', 1, ['status' => 'cancelled']);
    ($this->from)('AD3', 1, ['status' => 'booked', 'starts_at' => '2026-12-20 15:00:00', 'ends_at' => '2026-12-20 15:30:00']);
    ($this->from)('AD9', 1); // un anuncio que no se sabe de qué campaña es
    foreach (['Búsqueda Bogotá', 'busqueda+bogota', '9001', '', 'Otra cosa'] as $i => $tag) {
        $c = $this->visitContact($this->ws, "web-{$i}");
        $this->adVisit($this->ws, "anon-{$i}", 'paid_google', $tag, '2026-12-01 10:00:00', $c->id);
        $this->visit($c, '2026-12-01 15:00:00', ['status' => 'completed']);
    }
    $this->visit($this->visitContact($this->ws, 'sola'), '2026-12-02 15:00:00', ['status' => 'completed']);
    $this->visit($this->visitContact($this->ws, 'de-antes'), '2026-10-02 15:00:00', ['status' => 'completed']); // se agendó antes del periodo

    $r = ($this->api)()->assertOk()->json();
    $rows = [...$r['campaigns'], ...$r['unidentified']];
    foreach (['visits' => 14, 'arrived' => 10, 'missed' => 1, 'upcoming' => 1, 'unmarked' => 2, 'cancelled' => 1] as $k => $n) {
        expect([$k, $r['all'][$k]])->toBe([$k, $n])->and([$k, array_sum(array_column($rows, $k))])->toBe([$k, $n]);
    }
    foreach ($r['campaigns'] as $c) {
        expect(array_sum(array_column($c['ads'], 'visits')))->toBe($c['visits'])->and($c['visits'])->toBe($c['arrived'] + $c['missed'] + $c['upcoming'] + $c['unmarked']);
    }
    $by = collect($r['campaigns'])->keyBy(fn ($c) => $c['platform'].':'.($c['id'] ?? $c['name'] ?? '-'));
    expect($by['meta:C1'])->toMatchArray(['name' => 'Valoración gratis', 'spend' => '150000.00', 'visits' => 6, 'arrived' => 3, 'missed' => 1, 'unmarked' => 2, 'cancelled' => 1,
        'cost_per_visit' => '25000.00', 'cost_per_arrival' => '50000.00', 'why' => null])
        ->and($by['google:9001'])->toMatchArray(['name' => 'Búsqueda Bogotá', 'visits' => 3, 'arrived' => 3, 'chats' => null, 'sales' => null])
        ->and($by['google:Otra cosa'])->toMatchArray(['id' => null, 'visits' => 1])
        ->and($by['meta:-'])->toMatchArray(['visits' => 1]) // el anuncio que no se sabe de qué campaña es
        ->and($r['unidentified'])->toHaveCount(2)
        ->and($r['unidentified'][0])->toMatchArray(['reason' => 'campaign', 'platform' => 'google', 'visits' => 1])
        ->and($r['unidentified'][1])->toMatchArray(['reason' => 'none', 'visits' => 1])
        ->and($r['totals']['visits'])->toBe(13);
});

it('con menos de tres no dice cuánto costó cada una, y sin gasto en esas fechas tampoco', function () {
    $this->coveredMeta($this->ws);
    $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración', 'AD1', 90000);
    ($this->from)('AD1', 2);
    ($this->from)('AD1', 1, ['status' => 'no_show']);
    $this->adSpend($this->ws, '2026-09-01', 'C2', 'La de septiembre', 'AD2', 90000); // gastó antes del periodo
    ($this->from)('AD2', 4);

    $c = collect(($this->api)()->json('campaigns'))->keyBy('id');
    expect($c['C1'])->toMatchArray(['visits' => 3, 'arrived' => 2, 'cost_per_visit' => '30000.00', 'cost_per_arrival' => null, 'why' => null])
        ->and($c['C2'])->toMatchArray(['name' => 'La de septiembre', 'visits' => 4, 'spend' => '0.00', 'cost_per_visit' => null, 'cost_per_arrival' => null, 'why' => 'spend']);
});

it('si la cuenta de anuncios estuvo desconectada diez días no hay costo, y se dice hasta cuándo hay gasto', function () {
    $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración', 'AD1', 90000);
    $this->adSpend($this->ws, '2026-12-05', 'C1', 'Valoración', 'AD1', 90000);
    ($this->from)('AD1', 5);
    // Ya no hay una cuenta conectada: quedaron los días hasta el 5.
    $r = ($this->api)()->json();
    expect($r['campaigns'][0])->toMatchArray(['spend' => '180000.00', 'visits' => 5, 'cost_per_visit' => null, 'cost_per_arrival' => null, 'why' => 'partial'])
        ->and($r['totals'])->toMatchArray(['cost_per_arrival' => null, 'why' => 'partial'])
        ->and($r['notes'])->toHaveCount(1)->and($r['notes'][0])->toMatchArray(['platform' => 'meta', 'until' => '2026-12-05']);

    // Conectada otra vez, pero todavía le faltan esos días.
    $d = $this->coveredMeta($this->ws);
    $d->forceFill(['spend_through' => '2026-12-05'])->save();
    expect(($this->api)()->json('campaigns.0.why'))->toBe('partial');

    // Al día: el costo aparece.
    $d->forceFill(['spend_through' => '2026-12-14'])->save();
    expect(($this->api)()->json('campaigns.0'))->toMatchArray(['why' => null, 'cost_per_arrival' => '36000.00']);
});

it('el gasto en dólares de un negocio en pesos se pasa con la tasa de su día; sin tasa no hay costo', function () {
    $this->coveredMeta($this->ws);
    $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración', 'AD1', 30, ['currency' => 'USD']);
    $this->adSpend($this->ws, '2026-12-02', 'C1', 'Valoración', 'AD1', 30, ['currency' => 'USD']);
    ($this->from)('AD1', 3);
    expect(($this->api)()->json('campaigns.0'))->toMatchArray(['spend' => null, 'cost_per_visit' => null, 'why' => 'rate'])
        ->and(($this->api)()->json('missing_rate'))->toBeTrue();

    foreach (['2026-12-01' => '4000', '2026-12-02' => '4100'] as $date => $rate) {
        ExchangeRates::store($date, ['COP' => (float) $rate], 'prueba');
    }
    app(ExchangeRates::class)->forget();
    $r = ($this->api)()->json();
    expect($r['campaigns'][0])->toMatchArray(['spend' => '243000.00', 'cost_per_visit' => '81000.00', 'why' => null])->and($r['fx']['fx']['rate'])->toEqual(4100);
});

it('LinkedIn y una red sin conectar muestran sus citas y por qué no hay costo; el total cuenta solo lo que tiene gasto', function () {
    $this->coveredMeta($this->ws);
    $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración', 'AD1', 90000);
    ($this->from)('AD1', 3);
    foreach (['linkedin' => 2, 'google' => 4] as $platform => $n) {
        foreach (range(1, $n) as $i) {
            $c = $this->visitContact($this->ws, "{$platform}-{$i}");
            $this->adForm($c, $platform, '700', null, '2026-12-01 10:00:00');
            $this->visit($c, '2026-12-01 15:00:00', ['status' => 'completed']);
        }
    }
    $r = ($this->api)()->json();
    $c = collect($r['campaigns'])->keyBy('platform');
    expect($c['linkedin'])->toMatchArray(['visits' => 2, 'why' => 'linkedin', 'cost_per_visit' => null])
        ->and($c['google'])->toMatchArray(['visits' => 4, 'why' => 'account', 'cost_per_visit' => null])
        ->and($r['totals'])->toMatchArray(['visits' => 9, 'cost_per_visit' => '30000.00', 'cost_per_arrival' => '30000.00', 'why' => null])
        ->and($r['totals']['left_out'])->toEqualCanonicalizing(['google', 'linkedin'])
        ->and($r['fixes'])->toContain(['key' => 'account', 'platform' => 'google'])->not->toContain(['key' => 'account', 'platform' => 'linkedin']);
});

it('marcar una cita cambia el informe enseguida, y deshacer lo que dijo una persona la vuelve a dejar sin marcar', function () {
    $this->coveredMeta($this->ws);
    $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración', 'AD1', 90000);
    ($this->from)('AD1', 2);
    [$third] = ($this->from)('AD1', 1, ['status' => 'no_show']);
    $first = fn () => array_intersect_key(($this->api)()->json('campaigns.0'), array_flip(['arrived', 'missed', 'unmarked', 'cost_per_arrival']));
    expect($first())->toBe(['arrived' => 2, 'missed' => 0, 'unmarked' => 1, 'cost_per_arrival' => null]);

    $this->saidMissed($third);
    expect($first())->toBe(['arrived' => 2, 'missed' => 1, 'unmarked' => 0, 'cost_per_arrival' => null]);
    $this->saidMissed($third, '2026-12-14 12:01:00', 'appointment.mark-undone');
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(ChangeAppointment::class)->mark($this->ws, $third, 'completed'));
    expect($first())->toBe(['arrived' => 3, 'missed' => 0, 'unmarked' => 0, 'cost_per_arrival' => '30000.00']);
});

it('un negocio sin agenda sigue como antes, y solo lo ve quien ve los tableros', function () {
    DB::table('booking_services')->delete();
    expect(($this->api)()->assertOk()->json())->toBe(['enabled' => false]);
    $this->visitService($this->ws);
    expect(($this->api)()->json('enabled'))->toBeTrue();
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    ($this->api)('', $agent)->assertForbidden();
    ($this->api)('?from=ayer')->assertUnprocessable();
});

describe('la conclusión', function () {
    beforeEach(function () {
        $this->coveredMeta($this->ws);
        $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración gratis', 'AD1', 180000);
        $this->adSpend($this->ws, '2026-12-01', 'C2', 'Promo enero', 'AD3', 610000);
        $this->conclusion = fn () => ($this->api)()->json('conclusion');
    });

    it('dice cuál trae a cada persona por mucho menos, con las cifras de la tabla', function () {
        ($this->from)('AD1', 10);
        ($this->from)('AD3', 10);
        $c = ($this->conclusion)();
        expect($c['text'])->toBe('«Valoración gratis» trae cada persona que llega por $18.000; «Promo enero», por $61.000.')
            ->and($c['level'])->toBe('campaign')->and($c['best']['id'])->toBe('C1')->and($c['worst'])->toMatchArray(['id' => 'C2', 'cost' => '61000.00', 'arrived' => 10]);
    });

    it('calla con pocas citas, con una diferencia pequeña o si lo que falta por saber la puede borrar', function () {
        ($this->from)('AD1', 10);
        ($this->from)('AD3', 9);
        expect(($this->conclusion)())->toBeNull(); // nueve no alcanzan

        ($this->from)('AD3', 1);
        expect(($this->conclusion)())->not->toBeNull();
        // Once de «Promo enero» todavía pueden llegar: con todas ellas costaría 29.000, menos del doble.
        ($this->from)('AD3', 11, ['status' => 'booked', 'starts_at' => '2026-12-20 15:00:00', 'ends_at' => '2026-12-20 15:30:00']);
        expect(($this->conclusion)())->toBeNull();
    });

    it('ocho sesiones de una persona no son ocho personas', function () {
        $c = $this->visitContact($this->ws, 'Ana');
        $this->adChat($c, 'AD1', '2026-12-01 14:00:00');
        foreach (range(1, 10) as $i) {
            $this->visit($c, '2026-12-01 15:0'.($i - 1).':00', ['status' => 'completed']);
        }
        ($this->from)('AD3', 10);
        expect(($this->conclusion)())->toBeNull();
    });

    it('si a uno no le ha llegado nadie, lo dice sin inventarle un costo', function () {
        ($this->from)('AD1', 10);
        $visits = ($this->from)('AD3', 12, ['status' => 'no_show']);
        expect(($this->conclusion)())->toBeNull(); // las marcó la app: puede que hayan ido
        array_map(fn ($a) => $this->saidMissed($a), $visits);
        expect(($this->conclusion)()['text'])->toBe('«Valoración gratis» trae cada persona que llega por $18.000. «Promo enero» llevó 12 citas y todavía no ha llegado nadie.');
    });

    it('con una sola campaña compara sus anuncios', function () {
        $this->adSpend($this->ws, '2026-12-02', 'C1', 'Valoración gratis', 'AD2', 900000);
        ($this->from)('AD1', 10);
        ($this->from)('AD2', 10);
        $c = ($this->conclusion)();
        expect($c['level'])->toBe('ad')->and($c['text'])->toBe('«Anuncio AD1» trae cada persona que llega por $18.000; «Anuncio AD2», por $90.000.');
    });
});

it('lo ya calculado no se vuelve a calcular, hasta que cambia una cita, el gasto o la ventana de atribución', function () {
    $d = $this->coveredMeta($this->ws);
    $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración', 'AD1', 90000);
    $visits = ($this->from)('AD1', 3);
    DB::table('appointments')->update(['updated_at' => '2026-12-14 12:00:00']);
    $d->forceFill(['updated_at' => '2026-12-14 12:00:00'])->saveQuietly();
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(CurrentWorkspace::class)->run($this->ws->refresh(), fn () => app(AdVisitsReport::class)->handle($this->ws, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-16')));

        return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
    };
    expect($queries())->toBeGreaterThan(8)->and($queries())->toBeLessThan(6);

    DB::table('appointments')->where('id', $visits[0]->id)->update(['updated_at' => '2026-12-14 12:00:01']);
    expect($queries())->toBeGreaterThan(8)->and($queries())->toBeLessThan(6);
    $d->forceFill(['spend_through' => '2026-12-01', 'updated_at' => '2026-12-14 12:00:01'])->saveQuietly();
    expect($queries())->toBeGreaterThan(8)->and($queries())->toBeLessThan(6);
    $this->ws->forceFill(['settings' => ['attribution' => ['click_days' => 9]]])->save();
    expect($queries())->toBeGreaterThan(8);
});

it('un año de citas se lee con pocas consultas, sean diez o cien', function () {
    $this->destination($this->ws, Platform::Google);
    $count = function (int $n): int {
        ($this->from)('AD'.$n, $n);
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(CurrentWorkspace::class)->run($this->ws, fn () => app(AdVisitsReport::class)->handle($this->ws, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-16')));

        return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
    };
    $few = $count(4);
    expect($count(40))->toBeLessThanOrEqual($few + 1)->and(AdVisitsConclusion::MIN_VISITS)->toBe(10);
});
