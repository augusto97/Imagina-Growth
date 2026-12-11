<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Billing\Queries\PlatformReturn;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Money\ExchangeRates;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

/*
 * «Lo que te devolvió la plataforma» en Plan y facturación (0.29.0, A2): lo que generó la plataforma este mes frente a
 * lo que cuesta el plan, con el mes anterior y el detalle por fuente; la misma cifra de MoneyGenerated.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 10:00:00', 'America/Bogota'));
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'currency' => 'COP', 'timezone' => 'America/Bogota'])->save();
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'tienda_inicio', 'country' => 'CO']);
    app(PlanResolver::class)->refresh($this->ws);
    $this->url = "/api/w/{$this->ws->publicId()}/billing";

    $flow = strtoupper((string) Str::ulid());
    $dec = CarbonImmutable::parse('2026-12-05 12:00:00', 'America/Bogota');
    $nov = CarbonImmutable::parse('2026-11-12 12:00:00', 'America/Bogota');
    AgencyWorld::order($this->ws, 398000, ['attributed_flow_id' => $flow, 'paid_at' => $dec, 'created_at' => $dec]);
    AgencyWorld::order($this->ws, 199000, ['attributed_campaign_id' => strtoupper((string) Str::ulid()), 'paid_at' => $dec, 'created_at' => $dec]);
    AgencyWorld::order($this->ws, 50000, ['paid_at' => $dec, 'created_at' => $dec]); // venta del negocio, no de la plataforma
    AgencyWorld::order($this->ws, 99500, ['attributed_flow_id' => $flow, 'paid_at' => $nov, 'created_at' => $nov]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('este mes generó X; pagas Y: N veces, con el mes anterior y el detalle por fuente', function () {
    $r = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('return');

    expect($r['currency'])->toBe('COP')
        ->and($r['plan'])->toBe(['id' => 'tienda_inicio', 'name' => 'Tienda · Inicio'])
        ->and($r['price'])->toEqual(199000)
        ->and($r['price_source'])->toEqual(['amount' => 199000, 'currency' => 'COP'])
        ->and($r['reason'])->toBeNull()
        ->and($r['current']['generated'])->toEqual(597000)
        ->and($r['current']['ratio'])->toEqual(3.0)
        ->and($r['previous']['generated'])->toEqual(99500)
        ->and($r['previous']['ratio'])->toEqual(0.5)
        ->and($r['in_progress'])->toBeTrue()
        ->and($r['change_pct'])->toBeNull() // un mes en curso no se compara en porcentaje con uno completo
        ->and(collect($r['current']['sources'])->pluck('revenue', 'key')->all())->toEqual(['flows' => 398000, 'campaigns' => 199000]);

    // Una sola cifra: la de MoneyGenerated, la misma del Inicio y del reporte mensual.
    [$from, $to] = MoneyGenerated::month($this->ws);
    $money = app(CurrentWorkspace::class)->run($this->ws, fn () => app(MoneyGenerated::class)->forWorkspace($this->ws, $from, $to));
    expect((float) $money['total'])->toEqual($r['current']['generated']);

    // Un mes cerrado sí trae el cambio.
    $closed = app(CurrentWorkspace::class)->run($this->ws, fn () => app(PlatformReturn::class)->forMonth($this->ws, CarbonImmutable::parse('2026-11-20', 'America/Bogota')));
    expect($closed['in_progress'])->toBeFalse()->and($closed['current']['generated'])->toEqual(99500)->and($closed['current']['ratio'])->toEqual(0.5);
});

it('en otra moneda pasa el precio del plan con la tasa de cambio; sin tasa, lo generado sin veces', function () {
    $this->ws->forceFill(['country' => 'MX', 'currency' => 'MXN', 'timezone' => 'America/Mexico_City'])->save();
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['country' => 'MX']);

    $none = app(CurrentWorkspace::class)->run($this->ws, fn () => app(PlatformReturn::class)->forMonth($this->ws));
    expect($none['reason'])->toBe('no_rate')
        ->and($none['price'])->toBeNull()
        ->and($none['current']['ratio'])->toBeNull()
        ->and($none['current']['generated'])->toEqual(597000);

    DB::table('fx_rates')->insert(['date' => '2026-11-01', 'base' => 'USD', 'quote' => 'MXN', 'rate' => 18, 'source' => 'open.er-api.com', 'fetched_at' => now()]);
    $this->app->forgetInstance(ExchangeRates::class);
    $r = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('return');
    expect($r['currency'])->toBe('MXN')
        ->and($r['price_source'])->toEqual(['amount' => 49, 'currency' => 'USD'])
        ->and($r['price'])->toEqual(882) // 49 USD × 18
        ->and($r['reason'])->toBeNull()
        ->and($r['current']['ratio'])->toEqual(round(597000 / 882, 1));
});

it('con un plan sin costo muestra lo generado, sin veces', function () {
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'diagnostico']);
    app(PlanResolver::class)->refresh($this->ws);
    $r = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('return');
    expect($r['reason'])->toBe('free')->and($r['price'])->toBeNull()->and($r['current']['ratio'])->toBeNull()
        ->and($r['previous']['ratio'])->toBeNull()->and($r['current']['generated'])->toEqual(597000);

    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'plataforma']);
    app(PlanResolver::class)->refresh($this->ws);
    expect($this->actingAs($this->owner)->getJson($this->url)->json('return.reason'))->toBe('free');
});

it('lo ve quien ve Plan y facturación; no el resto del equipo', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson($this->url)->assertForbidden();
});
