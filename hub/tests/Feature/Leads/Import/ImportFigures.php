<?php

use App\Analytics\Semantic\MetricQuery;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Analytics\Semantic\Period;
use App\Domain\Agency\Reports\MonthlyReportFacts;
use App\Domain\Billing\Usage\UsageCalculator;
use App\Domain\Intelligence\Ai\Features\Assistant\AssistantContext;
use App\Domain\Intelligence\Insights\Detectors\LeadSourceCloseDetector;
use App\Domain\Intelligence\Insights\Detectors\LeadStats;
use App\Domain\Intelligence\Insights\Detectors\LeadsUnansweredDetector;
use App\Domain\Reports\WeeklyReport;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

/*
 * Todas las cifras que ve un negocio, pantalla por pantalla, para compararlas antes y después de traer el embudo de otro programa
 * (0.92.0). Las usan las pruebas de `tests/Feature/Leads/Import` con require_once (prefijo «figures»).
 */

/** Lo que sí cambia al traer un embudo, porque dice lo que hay ahora y no lo que se logró en el periodo. */
const FIGURES_NOW = [
    '~^leads/kpis\.open\.(count|hot)$~',                       // cuántos hay abiertos
    '~^leads/pace\.now\.open$~',
    '~^leads/team-report(#90)?\.(sellers\.\d+|unassigned|totals)\.open$~',
    '~^sections/customers\.(figures|next)\.~',                 // cuántas personas hay y cuántos leads abiertos
    '~^leads/board\.columns\.\d+\.(count|value|leads\.)~',     // el tablero muestra los abiertos que llegaron
    '~^leads/board\.closed_before$~',                          // y dice cuántos cerrados quedaron por fuera
    '~^services/results\.leads\.open\.(count|hot)$~',
    '~^asistente\.(leads_abiertos_por_etapa|leads_calientes)~',
    '~^leads/funnel\.stalled~',
    '~^overview\.contacts\.total$~',
    '~^onboarding\.steps\.\d+\.learned\.~',                    // lo que ya hay en la app, por origen
    '~^(strategies\.data|onboarding\.recommended)\.\d+\.potential\.~', // «tienes N contactos abiertos que todavía no deciden»
    '~^predictions\.coverage\.contacts$~',
    '~\.took_ms$~',                                           // cuánto tardó la consulta
    '~^consumption\.(ai\.|history\.\d+\.ai_usd$)~',           // mirar el embudo le pide a la IA que lo explique
];

/** @return array<string, mixed> cada cifra con su camino: `home.money.total` => '0.00' */
function figuresAll($test): array
{
    Cache::flush();
    $w = '/api/w/'.$test->ws->publicId().'/';
    $now = CarbonImmutable::now('America/Bogota');
    $range = 'from='.$now->startOfMonth()->toDateString().'&to='.$now->toDateString();
    $screens = [
        'home', 'home/detail?metric=sales&period=month', 'home/brief', 'overview', 'getting-started', 'onboarding', 'consumption', 'billing',
        ...array_map(fn (string $s) => 'sections/'.$s, ['customers', 'conversations', 'messages', 'onsite', 'results', 'settings']),
        ...array_map(fn (string $d) => 'analytics/'.$d.'?'.$range, ['summary', 'overview', 'channels', 'customers', 'products']),
        'analytics/query?'.$range.'&metrics=revenue,won_revenue,leads_new,leads_won,leads_won_value&dimensions=date',
        'services/results?'.$range, 'leads/kpis', 'leads/funnel', 'leads/pace', 'leads/team-report', 'leads/team-report?period=90', 'leads/today', 'leads/board', 'strategies', 'insights', 'predictions',
        'inbox/lost-sales', 'agency/overview', 'reports/preview', 'notices',
    ];
    $all = [];
    foreach ($screens as $path) {
        $key = strtok($path, '?').(str_contains($path, 'period=90') ? '#90' : '').(str_contains($path, 'metrics=') ? '#leads' : '');
        $response = $test->actingAs($test->owner)->getJson($w.$path);
        expect($response->status())->toBeLessThan(500, $path.': '.mb_substr((string) $response->getContent(), 0, 300));
        $all[$key] = $response->status() === 200 ? $response->json() : ['status' => $response->status()];
    }
    $all += app(CurrentWorkspace::class)->run($test->ws, function () use ($test, $now): array {
        app(CurrentWorkspace::class)->set($test->ws, WorkspaceRole::Owner); // la pantalla del asistente pide el rol

        return [
            'informe semanal' => app(WeeklyReport::class)->facts($test->ws, $now->startOfWeek()),
            'informe mensual' => app(MonthlyReportFacts::class)->build($test->ws, $now),
            'consumo' => ['contactos' => app(UsageCalculator::class)->contacts($test->ws->id, $now->startOfMonth(), $now->addDay())],
            'asistente' => app(AssistantContext::class)->build($test->ws, 'leads', null, (string) $test->owner->id)['facts'] ?? [],
            'hallazgos' => ['cierre' => LeadStats::closeRate($test->ws, $now->subDays(180), $now), 'valor' => LeadStats::avgWonValue($test->ws, $now->subDays(180), $now),
                'sin responder' => array_map(fn ($c) => $c->facts, app(LeadsUnansweredDetector::class)->detect($test->ws, $now)),
                'por fuente' => array_map(fn ($c) => $c->facts, app(LeadSourceCloseDetector::class)->detect($test->ws, $now))],
            'metricas' => app(MetricQueryRunner::class)->run($test->ws, new MetricQuery(['revenue', 'won_revenue', 'leads_new', 'leads_won', 'leads_won_value'], ['date'],
                new Period($now->startOfMonth()->subMonth(), $now->addDay(), 'America/Bogota', 'day'))),
        ];
    });
    $flat = [];
    foreach ($all as $screen => $data) {
        foreach (Arr::dot((array) $data) as $path => $value) {
            $flat[$screen.'.'.$path] = $value;
        }
    }

    return $flat;
}

/**
 * Las cifras que cambiaron, sin las que dicen lo que hay ahora (`FIGURES_NOW`).
 *
 * @return array<string, array{antes: mixed, despues: mixed}>
 */
function figuresChanged(array $before, array $after): array
{
    $changed = [];
    foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
        [$a, $b] = [$before[$key] ?? null, $after[$key] ?? null];
        if ($a == $b || collect(FIGURES_NOW)->contains(fn (string $p) => preg_match($p, (string) $key) === 1)) {
            continue;
        }
        $changed[$key] = ['antes' => $a, 'despues' => $b];
    }

    return $changed;
}
