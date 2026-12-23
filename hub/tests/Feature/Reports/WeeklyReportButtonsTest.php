<?php

use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Features\Analyst\WeeklyAnalyst;
use App\Domain\Intelligence\Ai\Features\Analyst\WeeklyFacts;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Reports\Mail\WeeklyReportMail;
use App\Domain\Reports\WeeklyReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * 0.84.0, R15 (auditoría de diciembre): los botones del informe semanal llevan a donde se hace lo que dicen, y sin IA el
 * informe usa las recomendaciones de verdad en lugar de pedir siempre el carrito abandonado.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->ai = FakeAiGateway::install()->failWith('provider');
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp']);
    $this->week = WeeklyReport::lastWeekStart($this->ws);
});

/** Una recomendación abierta con esa acción, la de más dinero. */
function wrbInsight($test, array $action, string $title = 'Un aviso de prueba', string $detector = 'slow_pages'): Insight
{
    return $test->inWs(fn () => Insight::query()->create([
        'detector_key' => $detector, 'severity' => 'opportunity', 'title' => $title, 'facts' => [], 'recommended_action' => $action,
        'estimated_impact_ws' => 100000, 'status' => 'new', 'fingerprint' => $detector.':'.Str::random(6), 'valid_until' => now()->addDays(7),
    ]));
}

/** A dónde lleva «Hazlo ahora» en el correo de esa semana. */
function wrbButton($test): string
{
    $html = (new WeeklyReportMail(app(WeeklyReport::class)->facts($test->ws, $test->week), 'Ana'))->render();
    preg_match('~<a[^>]+href="([^"]+)"[^>]*class="button[^"]*"~', $html, $m);

    return html_entity_decode($m[1] ?? '');
}

/** Prende el carrito abandonado de la biblioteca. */
function wrbCartOn($test): void
{
    $test->inWs(fn () => (new Flow)->forceFill(['workspace_id' => $test->ws->id, 'name' => 'Carrito abandonado', 'template_key' => 'abandoned_cart', 'status' => Flow::ACTIVE,
        'trigger' => ['type' => 'event', 'event' => 'cart.abandoned']])->save());
}

it('«Hazlo ahora» abre la página de la acción, también si está fuera del panel o se hace en la recomendación', function () {
    $panel = rtrim((string) config('igr.urls.app'), '/').'/w/'.$this->ws->publicId().'/';

    $insight = wrbInsight($this, ['label' => 'Abre PageSpeed para esa página', 'url' => 'https://pagespeed.web.dev/report?url=https%3A%2F%2Ftienda.test', 'kind' => 'url']);
    expect(wrbButton($this))->toBe('https://pagespeed.web.dev/report?url=https%3A%2F%2Ftienda.test');

    // Lo que se hace con un clic se hace en la recomendación: ahí está «Hacer ahora» con sus datos.
    $insight->forceFill(['recommended_action' => ['label' => 'Crea el grupo', 'to' => 'segmentos', 'kind' => 'create_segment', 'payload' => ['name' => 'Los que miraron', 'definition' => []]]])->save();
    expect(wrbButton($this))->toBe($panel.'hallazgos/'.$insight->publicId());

    $insight->forceFill(['recommended_action' => ['label' => 'Ver el embudo', 'to' => 'analitica/embudo']])->save();
    expect(wrbButton($this))->toBe($panel.'analitica/embudo');
});

it('sin IA, las acciones del análisis salen de las recomendaciones y nunca piden prender lo que ya está prendido', function () {
    wrbInsight($this, ['label' => 'Abre PageSpeed para esa página', 'url' => 'https://pagespeed.web.dev/', 'kind' => 'url'], 'La página de inicio tarda 6 segundos');
    $facts = app(WeeklyFacts::class)->build($this->ws, $this->week);
    $report = app(WeeklyAnalyst::class)->handle($this->ws, $this->week);

    // La primera es la recomendación, con su título y su enlace; el texto también la nombra.
    $id = $facts['hallazgos'][0]['id'];
    expect($report->source)->toBe('fallback')
        ->and($report->actions[0])->toMatchArray(['titulo' => 'Abre PageSpeed para esa página', 'detalle' => 'La página de inicio tarda 6 segundos', 'ruta' => 'hallazgos/'.$id])
        ->and($report->body_markdown)->toContain('La página de inicio tarda 6 segundos')
        ->and($report->actions)->toHaveCount(3)
        // Luego, prender una estrategia que falta, con su nombre y en su página.
        ->and(array_column($report->actions, 'titulo'))->toContain('Prende «Recupera carritos abandonados»')
        ->and(array_column($report->actions, 'ruta'))->toContain('estrategias/abandoned_cart')
        ->and(json_encode($report->actions, JSON_UNESCAPED_UNICODE))->not->toContain('hallazgos"')->not->toContain('Mira tus hallazgos');

    wrbCartOn($this);
    DB::table('insights')->where('workspace_id', $this->ws->id)->update(['status' => 'dismissed']);
    $report = app(WeeklyAnalyst::class)->handle($this->ws, $this->week, true);
    expect($report->actions)->toHaveCount(3)
        ->and(mb_strtolower((string) json_encode($report->actions, JSON_UNESCAPED_UNICODE)))->not->toContain('carrito')->not->toContain('hallazgos detectados')
        ->and(array_column($report->actions, 'titulo'))->toContain('Mira tus recomendaciones');
});

it('con IA, sabe lo que ya está prendido y una acción que lo vuelva a pedir se cambia por otra', function () {
    wrbCartOn($this);
    $facts = app(WeeklyFacts::class)->build($this->ws, $this->week);
    expect($facts['ya_prendido'])->toContain('Recupera carritos abandonados')
        ->and($facts['automatizaciones_prendidas'])->toBe(['abandoned_cart'])
        ->and(WeeklyAnalyst::system($facts['automatizaciones_prendidas']))->toContain('second_purchase')->not->toContain('abandoned_cart,');

    $this->ai = FakeAiGateway::install()->replyJson(['resumen' => 'Tuviste una semana tranquila.', 'por_que' => 'No hay datos para saberlo.', 'acciones' => [
        ['titulo' => 'Activa el carrito abandonado', 'detalle' => 'Recupera ventas.', 'tipo' => 'flujo', 'destino' => 'abandoned_cart'],
        ['titulo' => 'Prende la segunda compra', 'detalle' => 'Que vuelvan.', 'tipo' => 'flujo', 'destino' => 'second_purchase'],
        ['titulo' => 'Responde los chats', 'detalle' => 'Hay clientes esperando.', 'tipo' => 'ruta', 'destino' => 'bandeja'],
    ]]);
    $report = app(WeeklyAnalyst::class)->handle($this->ws, $this->week, true);
    expect($report->source)->toBe('ai')->and($report->actions)->toHaveCount(3)
        ->and(array_column($report->actions, 'ruta'))->toContain('flujos?biblioteca=second_purchase')->toContain('bandeja')->not->toContain('flujos?biblioteca=abandoned_cart');
});
