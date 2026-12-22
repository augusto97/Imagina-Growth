<?php

use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Jobs\BackfillAdSpend;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Models\AdSpendDaily;
use App\Support\Money\ExchangeRates;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\MeasurementFixtures;

/*
 * El gasto de 90 días y el retorno (0.75.0): con solo los tres días de la importación diaria, el retorno de un mes salía
 * diez veces más alto, y el gasto en dólares se dividía como si fueran pesos.
 */

uses(MeasurementFixtures::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00:00', 'UTC'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
    $this->url = "/api/w/{$this->ws->publicId()}";
    $this->asked = new ArrayObject;
    // Meta responde un gasto por cada día pedido; `failWhen` decide si esa petición falla.
    $this->failWhen = fn (array $range): bool => false;
    Http::fake(['graph.facebook.com/*/insights*' => function ($r) {
        $range = json_decode((string) $r['time_range'], true);
        $this->asked->append([$range['since'], $range['until']]);
        if (($this->failWhen)($range)) {
            return Http::response(['error' => ['message' => 'Please reduce the amount of data', 'code' => 1]], 500);
        }
        $data = [];
        for ($d = CarbonImmutable::parse($range['since']); $d->toDateString() <= $range['until']; $d = $d->addDay()) {
            $data[] = ['date_start' => $d->toDateString(), 'campaign_id' => 'c1', 'campaign_name' => 'Dic', 'adset_id' => 's', 'ad_id' => 'a1', 'spend' => '10', 'impressions' => '1', 'clicks' => '1', 'account_currency' => 'USD'];
        }

        return Http::response(['data' => $data]);
    }, 'graph.facebook.com/*' => Http::response(['id' => '123456789012345', 'name' => 'Píxel'])]);
});

function spendIn($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

function spendOrder($test, float $total, string $at, array $cols = []): void
{
    DB::table('orders')->insert($cols + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'site_id' => 'S1',
        'external_id' => (string) random_int(1, 999_999_999), 'status' => 'completed', 'is_paid' => true, 'paid_at' => $at, 'currency' => 'COP',
        'total' => $total, 'total_ws' => $total, 'cost_ws' => $total / 2, 'channel_last' => 'paid_meta', 'created_at' => $at, 'updated_at' => $at]);
}

it('al conectar la cuenta trae 90 días por partes, del más nuevo al más viejo', function () {
    $this->actingAs($this->owner)->postJson("{$this->url}/measurement/destinations", ['platform' => 'meta',
        'credentials' => ['dataset_id' => '123456789012345', 'access_token' => 'EAAB-x', 'ad_account_id' => 'act_998877']])->assertCreated();

    expect($this->asked[0])->toBe(['2026-12-12', '2026-12-21'])->and($this->asked[1])->toBe(['2026-12-02', '2026-12-11'])->and($this->asked)->toHaveCount(9);
    spendIn($this, function () {
        $d = AdDestination::query()->sole();
        expect(AdSpendDaily::query()->count())->toBe(90)
            ->and($d->spend_from->toDateString())->toBe('2026-09-23')->and($d->spend_through->toDateString())->toBe('2026-12-21')
            ->and($d->spend_filled_at)->not->toBeNull()->and($d->spend_account)->toBe('998877');
    });

    // Guardar otra cosa no lo repite; cambiar de cuenta de anuncios, sí.
    $id = spendIn($this, fn () => AdDestination::query()->sole()->publicId());
    $this->actingAs($this->owner)->patchJson("{$this->url}/measurement/destinations/{$id}", ['name' => 'Mi píxel'])->assertOk();
    expect($this->asked)->toHaveCount(9);
    $this->actingAs($this->owner)->patchJson("{$this->url}/measurement/destinations/{$id}", ['credentials' => ['ad_account_id' => '555']])->assertOk();
    expect($this->asked)->toHaveCount(18);
});

it('si Meta pide menos datos, baja los días y espera; después de las esperas deja el motivo', function () {
    Queue::fake();
    $meta = $this->destination($this->ws, Platform::Meta);
    $run = function (?BackfillAdSpend $job) {
        spendIn($this, fn () => app()->call([$job, 'handle']));

        return Queue::pushed(BackfillAdSpend::class)->last();
    };
    $this->failWhen = fn (array $r) => CarbonImmutable::parse($r['since'])->diffInDays($r['until']) >= 5;

    $next = $run(new BackfillAdSpend($this->ws->id, $meta->id));
    expect([$next->days, $next->failures, $next->delay])->toBe([5, 1, 300]);
    $next = $run($next);
    expect([$next->days, $next->failures, $next->delay])->toBe([5, 0, 5])
        ->and(spendIn($this, fn () => $meta->fresh())->spend_from->toDateString())->toBe('2026-12-17')
        ->and(spendIn($this, fn () => $meta->fresh())->last_error)->toBeNull();

    $this->failWhen = fn () => true;
    foreach (range(1, 4) as $i) {
        $count = Queue::pushed(BackfillAdSpend::class)->count();
        $next = $run($next);
    }
    expect(Queue::pushed(BackfillAdSpend::class)->count())->toBe($count);
    $fresh = spendIn($this, fn () => $meta->fresh());
    expect($fresh->spend_error)->toContain('Please reduce the amount of data')->and($fresh->spend_filled_at)->toBeNull()
        ->and($fresh->spend_from->toDateString())->toBe('2026-12-17');
});

it('las cuentas que ya estaban conectadas se rellenan una sola vez, hasta lo más viejo que tenían', function () {
    $meta = $this->destination($this->ws, Platform::Meta);
    spendIn($this, fn () => AdSpendDaily::query()->insert(['workspace_id' => $this->ws->id, 'platform' => 'meta', 'date' => '2026-08-20', 'campaign_id' => 'c1', 'adset_id' => 's',
        'ad_id' => 'a1', 'spend' => 1, 'currency' => 'USD', 'impressions' => 1, 'clicks' => 1, 'created_at' => now(), 'updated_at' => now()]));

    $this->artisan('igr:ad-spend:import', ['--pending' => true])->assertSuccessful();
    $requests = count($this->asked);
    $this->artisan('igr:ad-spend:import', ['--pending' => true])->assertSuccessful();

    expect(spendIn($this, fn () => $meta->fresh())->spend_from->toDateString())->toBe('2026-08-20')
        ->and($this->asked)->toHaveCount($requests)
        ->and(collect(app(Schedule::class)->events())->contains(fn ($e) => str_contains((string) $e->command, 'igr:ad-spend:import --pending')))->toBeTrue();
});

it('después de noches que fallaron pide desde el último día completo', function () {
    $meta = $this->coveredMeta($this->ws);
    $meta->forceFill(['spend_through' => '2026-12-05', 'spend_error' => 'caído', 'last_error' => 'caído'])->save();

    $this->artisan('igr:ad-spend:import')->assertSuccessful();

    $fresh = spendIn($this, fn () => $meta->fresh());
    expect($this->asked->getArrayCopy())->toBe([['2026-12-05', '2026-12-14'], ['2026-12-15', '2026-12-21']])
        ->and($fresh->spend_through->toDateString())->toBe('2026-12-21')->and($fresh->spend_error)->toBeNull()->and($fresh->last_error)->toBeNull();

    // Al día, los tres de siempre.
    $this->asked->exchangeArray([]);
    $this->artisan('igr:ad-spend:import')->assertSuccessful();
    expect($this->asked->getArrayCopy())->toBe([['2026-12-19', '2026-12-21']]);
});

describe('el retorno', function () {
    beforeEach(function () {
        $this->useIngestInfrastructure();
        $this->meta = $this->coveredMeta($this->ws);
        ExchangeRates::store('2026-12-01', ['COP' => 4000.0, 'MXN' => 20.0], 'prueba');
        $this->spend = fn (string $date, float $amount, string $currency = 'USD') => DB::table('ad_spend_daily')->insert(['workspace_id' => $this->ws->id, 'platform' => 'meta', 'date' => $date,
            'campaign_id' => 'C1', 'campaign_name' => 'Navidad', 'adset_id' => 'S', 'ad_id' => 'A-'.$currency, 'spend' => $amount, 'currency' => $currency, 'impressions' => 1, 'clicks' => 1, 'created_at' => now(), 'updated_at' => now()]);
        ($this->spend)('2026-12-10', 100);
        spendOrder($this, 800000, '2026-12-11 15:00:00');
        $this->get30 = fn (string $path) => $this->actingAs($this->owner)->getJson("{$this->url}/{$path}".(str_contains($path, '?') ? '&' : '?').'from=2026-12-02&to=2026-12-21')->assertOk();
        $this->channel = fn () => collect(($this->get30)('analytics/channels')->json('data.channels'))->firstWhere('channel', 'paid_meta');
    });

    it('Canales, Rentabilidad y «Chats y ventas» pasan el gasto en dólares a pesos con la misma tasa', function () {
        ($this->spend)('2026-12-12', 200, 'MXN'); // 200 MXN = 10 USD = 40.000 COP

        $res = ($this->get30)('analytics/channels');
        expect(($this->channel)())->toMatchArray(['spend' => 440000, 'roas' => 1.82])
            ->and($res->json('data.ad_spend.fx.fx.rate'))->toEqual(4000)->and($res->json('data.ad_spend.notes'))->toBe([]);

        $profit = ($this->get30)('analytics/profitability')->json('data');
        expect($profit['ad_spend'])->toBe(['meta' => 440000])->and($profit['mer'])->toBe(1.82)->and($profit['roas_by_platform'])->toBe(['meta' => 1.82]);

        expect(($this->get30)('measurement/ad-chats')->json('totals.spend'))->toBe('440000.00');
    });

    it('sin la tasa de un día no suma ni divide: lo dice', function () {
        ($this->spend)('2026-12-12', 50, 'PEN');

        expect(($this->channel)())->toMatchArray(['spend' => null, 'roas' => null, 'cac' => null])
            ->and(($this->get30)('analytics/channels')->json('data.ad_spend.missing_rate'))->toBeTrue()
            ->and(($this->get30)('analytics/profitability')->json('data'))->toMatchArray(['ad_spend' => ['meta' => null], 'mer' => null, 'roas_by_platform' => []]);
        $chats = ($this->get30)('measurement/ad-chats');
        expect($chats->json('missing_rate'))->toBeTrue()->and($chats->json('totals.spend'))->toBeNull()->and($chats->json('totals.return'))->toBeNull();
    });

    it('dice cuántos pedidos en otra moneda no suman por falta de tasa', function () {
        spendOrder($this, 90, '2026-12-11 15:00:00', ['currency' => 'PEN', 'total_ws' => null]);

        expect(($this->get30)('analytics/overview')->json('orders_without_rate'))->toBe(1);
    });

    it('con el periodo a medias dice desde cuándo hay gasto y no calcula el retorno', function () {
        $this->meta->forceFill(['spend_from' => '2026-12-09', 'spend_filled_at' => null])->save();
        $note = [['platform' => 'meta', 'since' => '2026-12-09', 'until' => null, 'filling' => true]];

        expect(($this->channel)())->toMatchArray(['spend' => 400000, 'roas' => null, 'cac' => null])
            ->and(($this->get30)('analytics/channels')->json('data.ad_spend.notes'))->toBe($note)
            ->and(($this->get30)('analytics/profitability')->json('data'))->toMatchArray(['mer' => null, 'roas_by_platform' => []])
            ->and(($this->get30)('measurement/ad-chats')->json('notes'))->toBe($note)
            ->and(($this->get30)('measurement/ad-chats')->json('totals.return'))->toBeNull()
            ->and(($this->get30)('measurement/spend')->json('notes'))->toBe($note);
    });

    it('si la importación lleva días sin llegar, tampoco; una noche de retraso no cuenta', function () {
        $this->meta->forceFill(['spend_through' => '2026-12-20'])->save();
        expect(($this->channel)()['roas'])->toEqual(2);

        $this->travel(2)->hours(); // otra clave de caché
        $this->meta->forceFill(['spend_through' => '2026-12-15'])->save();
        expect(($this->channel)()['roas'])->toBeNull()
            ->and(($this->get30)('analytics/channels')->json('data.ad_spend.notes.0.until'))->toBe('2026-12-15');
    });
});

it('que falle el gasto no tapa el error de un envío, ni arreglarlo lo borra (0.77.0)', function () {
    Queue::fake();
    $meta = $this->destination($this->ws, Platform::Meta);
    $fresh = fn () => spendIn($this, fn () => $meta->fresh());
    $spend = fn () => spendIn($this, fn () => app()->call([new BackfillAdSpend($this->ws->id, $meta->id, failures: 3, days: 1), 'handle']));
    spendIn($this, fn () => $meta->recordDelivery('meta_capi', 'El token venció.'));

    $this->failWhen = fn () => true;
    $spend();
    expect($fresh())->last_error->toBe('El token venció.')->spend_error->toContain('Please reduce the amount of data');

    // El píxel vuelve a recibir: queda a la vista lo que todavía falla.
    spendIn($this, fn () => $fresh()->recordDelivery('meta_capi', null));
    expect($fresh()->last_error)->toContain('Please reduce the amount of data');

    spendIn($this, fn () => $fresh()->recordDelivery('meta_capi', 'El token venció.'));
    $this->failWhen = fn () => false;
    $spend();
    expect($fresh())->last_error->toBe('El token venció.')->spend_error->toBeNull();
});
