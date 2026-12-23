<?php

use App\Domain\Agency\Reports\MonthlyReports;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

/*
 * Resultados → Resumen (GET analytics/summary) e Informes (GET reports con a quién llegan y GET reports/preview):
 * rediseño v2, frente de Resultados.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-18 15:00:00', 'America/Bogota'));
    $this->w = AgencyWorld::make($this);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function summaryMessage(string $workspaceId, string $channel): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('messages')->insert(['id' => $id, 'workspace_id' => $workspaceId, 'channel' => $channel, 'kind' => 'marketing', 'source_type' => 'campaign', 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** El negocio ya vendía desde agosto: el periodo anterior sirve para comparar (0.84.0, `HistoryStart`). */
function summarySellingSinceAugust(Workspace $ws): void
{
    $at = CarbonImmutable::parse('2026-08-03 09:00', 'America/Bogota')->utc();
    AgencyWorld::order($ws, 10000, ['paid_at' => $at, 'created_at' => $at]);
}

it('el resumen da las ventas, el dinero generado por estrategia y por canal, y lo compara con el periodo anterior', function () {
    $ws = $this->w->a;
    summarySellingSinceAugust($ws);
    AgencyWorld::order($ws, 300000, ['attributed_campaign_id' => strtoupper((string) Str::ulid()), 'attributed_message_id' => summaryMessage($ws->id, 'whatsapp')]);
    AgencyWorld::order($ws, 100000, ['attributed_campaign_id' => strtoupper((string) Str::ulid()), 'attributed_message_id' => summaryMessage($ws->id, 'email')]);
    AgencyWorld::order($ws, 600000);                                                                     // la tienda sola
    AgencyWorld::order($ws, 50000, ['attributed_campaign_id' => strtoupper((string) Str::ulid()), 'paid_at' => now()->subDays(40), 'created_at' => now()->subDays(40)]);
    AgencyWorld::order($ws, 20000, ['paid_at' => now()->subDays(100), 'created_at' => now()->subDays(100)]); // ya vendía antes del periodo anterior: se compara (0.84.0)
    AgencyWorld::order($this->w->b, 999999, ['attributed_campaign_id' => strtoupper((string) Str::ulid())]); // otro espacio de trabajo

    $res = $this->actingAs($this->w->clientOwnerA)->getJson($this->w->api($ws, 'analytics/summary?from=2026-10-20&to=2026-11-18&compare=previous'))->assertOk();
    $data = $res->json('data');

    expect($res->json('dashboard'))->toBe('summary')
        ->and($data['generated']['total'])->toEqual(400000)
        ->and($data['generated']['orders'])->toBe(2)
        ->and($data['generated']['store_total'])->toEqual(1000000)
        ->and($data['generated']['share_pct'])->toEqual(40)
        ->and($data['generated']['previous']['total'])->toEqual(50000)
        ->and($data['generated']['change_pct'])->toEqual(700)
        ->and(collect($data['by_strategy'])->firstWhere('bucket', 'campaigns'))->toMatchArray(['strategy' => null, 'name' => 'Campañas', 'revenue' => 400000, 'orders' => 2, 'previous' => 50000])
        ->and(collect($data['by_channel'])->pluck('revenue', 'channel')->all())->toEqual(['whatsapp' => 300000, 'email' => 100000])
        ->and(collect($data['by_channel'])->firstWhere('channel', 'email')['previous'])->toEqual(0)
        ->and($data)->toHaveKeys(['business_type', 'sales', 'series', 'insights']);
});

it('sin comparación no inventa el periodo anterior y el resumen pide poder ver tableros', function () {
    $ws = $this->w->a;
    $res = $this->actingAs($this->w->clientOwnerA)->getJson($this->w->api($ws, 'analytics/summary?from=2026-11-01&to=2026-11-18&compare=none'))->assertOk();
    expect($res->json('data.generated.previous'))->toBeNull()->and($res->json('data.generated.change_pct'))->toBeNull()
        ->and($res->json('data.by_channel'))->toBe([]);

    $agent = $this->addMember($ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson($this->w->api($ws, 'analytics/summary'))->assertForbidden();
});

/** Una estrategia prendida o una campaña que salió (0.33.0, R9). */
function summaryStrategy(string $workspaceId, string $key, string $at): void
{
    DB::table('workspace_strategies')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $workspaceId, 'strategy_key' => $key, 'status' => 'active',
        'activated_at' => CarbonImmutable::parse($at, 'America/Bogota')->utc(), 'created_at' => now(), 'updated_at' => now()]);
}

function summaryCampaign(string $workspaceId, string $name, string $at): void
{
    DB::table('campaigns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $workspaceId, 'name' => $name, 'channel' => 'whatsapp', 'status' => 'sent',
        'audience' => json_encode([]), 'started_at' => CarbonImmutable::parse($at, 'America/Bogota')->utc(), 'created_at' => now(), 'updated_at' => now()]);
}

it('la gráfica explica el cambio: el periodo anterior alineado y los días en que se prendió una estrategia o salió una campaña', function () {
    $ws = $this->w->a;
    summarySellingSinceAugust($ws);
    AgencyWorld::order($ws, 300000);
    AgencyWorld::order($ws, 50000, ['paid_at' => now()->subDays(40), 'created_at' => now()->subDays(40)]);   // en el periodo anterior
    AgencyWorld::order($ws, 20000, ['paid_at' => now()->subDays(100), 'created_at' => now()->subDays(100)]); // ya vendía antes: se compara (0.84.0)
    summaryStrategy($ws->id, 'abandoned_cart', '2026-11-10 09:00');
    summaryStrategy($ws->id, 'winback', '2026-09-01 09:00');                                                // antes del periodo
    summaryCampaign($ws->id, 'Black Friday', '2026-11-12 23:30');                                           // de noche en Bogotá: día 12
    summaryCampaign($this->w->b->id, 'De otro negocio', '2026-11-12 10:00');

    $data = $this->actingAs($this->w->clientOwnerA)->getJson($this->w->api($ws, 'analytics/summary?from=2026-10-20&to=2026-11-18&compare=previous'))->assertOk()->json('data');
    expect($data['previous_series'])->toHaveCount(count($data['series']))
        ->and(collect($data['previous_series'])->sum('revenue'))->toEqual(50000)
        ->and($data['previous_series'][0]['date'])->toBe('2026-09-20')
        ->and($data['markers'])->toBe([
            ['date' => '2026-11-10', 'bucket' => '2026-11-10', 'kind' => 'strategy', 'name' => 'Recupera carritos abandonados'],
            ['date' => '2026-11-12', 'bucket' => '2026-11-12', 'kind' => 'campaign', 'name' => 'Black Friday'],
        ]);

    // Por semana, cada marcador cae en la semana (de lunes) donde pasó; sin comparación no hay serie anterior.
    $weekly = $this->actingAs($this->w->clientOwnerA)->getJson($this->w->api($ws, 'analytics/summary?from=2026-06-01&to=2026-11-18&compare=none'))->assertOk()->json('data');
    expect($weekly['previous_series'])->toBeNull()
        ->and(collect($weekly['markers'])->pluck('bucket', 'name')->all())->toBe(['Recupera a los clientes que se están yendo' => '2026-08-31', 'Recupera carritos abandonados' => '2026-11-09', 'Black Friday' => '2026-11-09'])
        ->and(collect($weekly['series'])->pluck('date')->all())->toContain('2026-11-09');

    // El tablero de Inicio de Analítica trae lo mismo.
    $overview = $this->actingAs($this->w->clientOwnerA)->getJson($this->w->api($ws, 'analytics/overview?from=2026-10-20&to=2026-11-18&compare=previous'))->assertOk()->json('data');
    expect(collect($overview['previous_series'])->sum('revenue'))->toEqual(50000)
        ->and(collect($overview['markers'])->pluck('name')->all())->toBe(['Recupera carritos abandonados', 'Black Friday']);
});

it('Informes dice a quién llega cada informe y da la vista previa del mes sin guardarlo', function () {
    $ws = $this->w->a;
    AgencyWorld::order($ws, 250000, ['paid_at' => now()->subMonth(), 'created_at' => now()->subMonth()]);
    $ws->users()->updateExistingPivot($this->w->clientOwnerA->id, ['notifications' => json_encode(['weekly_report' => false])]);

    $index = $this->actingAs($this->w->clientOwnerA)->getJson($this->w->api($ws, 'reports'))->assertOk();
    expect($index->json('recipients.monthly.count'))->toBe(MonthlyReports::recipients($ws)->count())
        ->and($index->json('recipients.monthly.count'))->toBeGreaterThan(0)
        ->and($index->json('recipients.weekly.count'))->toBe($index->json('recipients.monthly.count') - 1)
        ->and(implode(' ', $index->json('recipients.monthly.masked')))->not->toContain((string) $this->w->clientOwnerA->email);

    $preview = $this->actingAs($this->w->clientOwnerA)->getJson($this->w->api($ws, 'reports/preview'))->assertOk();
    expect($preview->json('period'))->toBe('2026-10')
        ->and($preview->json('facts.periodo.mes'))->toBe('2026-10')
        ->and($preview->json('facts.kpis.0.valor'))->toEqual(250000)
        ->and(DB::table('monthly_reports')->where('workspace_id', $ws->id)->count())->toBe(0);
    $this->actingAs($this->w->clientOwnerA)->getJson($this->w->api($ws, 'reports/preview?month=2026-13'))->assertUnprocessable();
});
