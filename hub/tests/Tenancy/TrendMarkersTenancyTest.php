<?php

use App\Analytics\Dashboards\TrendContext;
use App\Analytics\Semantic\Period;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Las marcas de las gráficas (0.33.0, R9, hub/CLAUDE.md §4): las estrategias que se prendieron y las campañas que
 * salieron son de cada espacio de trabajo, aunque sean del mismo día.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    foreach (['a' => 'abandoned_cart', 'b' => 'winback'] as $k => $strategy) {
        $ws = $this->workspaceFor($this->userWith2fa(), "Negocio {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
        DB::table('workspace_strategies')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'strategy_key' => $strategy, 'status' => 'active',
            'activated_at' => '2026-12-05 15:00:00', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('campaigns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'name' => "Campaña {$k}", 'channel' => 'whatsapp', 'status' => 'sent',
            'audience' => json_encode([]), 'started_at' => '2026-12-06 15:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $this->{$k} = $ws;
    }
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('cada espacio de trabajo ve solo sus estrategias y campañas en la gráfica', function () {
    $period = Period::make('America/Bogota', '2026-12-01', '2026-12-14');
    foreach (['a' => 'Recupera carritos abandonados', 'b' => 'Recupera a los clientes que se están yendo'] as $k => $name) {
        $markers = app(CurrentWorkspace::class)->run($this->{$k}, fn () => TrendContext::markers($this->{$k}, $period, app(StrategyCatalog::class)));
        expect(collect($markers)->pluck('name')->all())->toBe([$name, "Campaña {$k}"]);
    }
});
