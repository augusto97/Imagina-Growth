<?php

use App\Domain\Intelligence\Ai\Features\Analyst\WeeklyAnalyst;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Reports\Mail\WeeklyReportMail;
use App\Domain\Reports\SendWeeklyReport;
use App\Domain\Reports\WeeklyReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * El correo de la semana dice cada cosa una vez (0.84.0). Sin IA traía las cifras dos veces, lo que encontramos tres y dos «acciones»
 * distintas, y pegaba en un párrafo lo que iba aparte.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->ai = FakeAiGateway::install()->failWith('provider');
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp']);
    $this->week = WeeklyReport::lastWeekStart($this->ws);
    foreach ([['La página de inicio tarda 6 segundos', 300000], ['37 clientes valiosos están en riesgo', 200000], ['8 búsquedas no encuentran nada', null]] as [$title, $impact]) {
        $this->inWs(fn () => Insight::query()->create([
            'detector_key' => 'slow_pages', 'severity' => 'opportunity', 'title' => $title, 'facts' => [], 'status' => 'new',
            'recommended_action' => ['label' => 'Arregla: '.$title, 'to' => 'analitica/'.Str::slug($title)],
            'estimated_impact_ws' => $impact, 'fingerprint' => Str::random(12), 'valid_until' => now()->addDays(7),
        ]));
    }
});

/** El correo que sale esa semana. */
function wmoMail($test): string
{
    Mail::fake();
    app(SendWeeklyReport::class)->handle($test->ws, $test->week, true);
    $html = '';
    Mail::assertQueued(WeeklyReportMail::class, function (WeeklyReportMail $m) use (&$html) {
        $html = $m->render();

        return true;
    });

    return html_entity_decode($html);
}

it('sin IA, cada cifra, cada recomendación y la acción principal salen una sola vez', function () {
    $html = wmoMail($this);
    $text = (string) preg_replace('/\s+/u', ' ', strip_tags($html));

    expect($text)->toContain('Así le fue a')->toContain('del 9 al 15 de noviembre de 2026')
        ->toContain('Qué hacer esta semana')->not->toContain('Así le fue a tu negocio esta semana')
        ->not->toContain('Lo que encontramos')->not->toContain('Tu acción de esta semana')
        ->and(substr_count($text, 'Ticket promedio'))->toBe(1);
    foreach (['La página de inicio tarda 6 segundos', '37 clientes valiosos están en riesgo', '8 búsquedas no encuentran nada'] as $title) {
        // Una como título de la acción («Arregla: …») y una como su detalle.
        expect(substr_count($text, $title))->toBe(2);
    }
    // Lo que está en juego va con su acción, y el botón es la primera.
    preg_match('~<a[^>]+href="([^"]+)"[^>]*class="button[^"]*"~', $html, $button);
    expect($text)->toContain('unos '.Money::format(300000, 'COP').' en juego')
        ->and($button[1] ?? '')->toEndWith('/analitica/la-pagina-de-inicio-tarda-6-segundos')
        ->and(substr_count($html, 'class="button'))->toBe(1);
});

it('con IA van su análisis y sus acciones, y lo que encontramos que no esté ya en ellas', function () {
    $this->ai = FakeAiGateway::install()->replyJson(['resumen' => 'Tuviste una semana tranquila.', 'por_que' => 'No hay datos para saberlo.', 'acciones' => [
        ['titulo' => 'Mejora tu inicio', 'detalle' => 'La página de inicio tarda 6 segundos', 'tipo' => 'ruta', 'destino' => 'medicion'],
        ['titulo' => 'Responde los chats', 'detalle' => 'Hay clientes esperando.', 'tipo' => 'ruta', 'destino' => 'bandeja'],
        ['titulo' => 'Mira tus resultados', 'detalle' => 'Cómo vas.', 'tipo' => 'ruta', 'destino' => 'resultados'],
    ]]);
    $text = (string) preg_replace('/\s+/u', ' ', strip_tags(wmoMail($this)));
    expect($text)->toContain('El análisis de la semana')->toContain('Tuviste una semana tranquila.')->toContain('Escrito con IA')
        ->toContain('Otras recomendaciones')->toContain('37 clientes valiosos están en riesgo')
        ->and(substr_count($text, 'La página de inicio tarda 6 segundos'))->toBe(1);
});

it('el cambio de una tasa va en puntos, no en el porcentaje de un porcentaje', function () {
    $facts = app(WeeklyReport::class)->facts($this->ws, $this->week);
    $facts['numbers'] = [WeeklyReport::number('revenue', 150000, 100000), WeeklyReport::number('conversion_rate', 0.0152, 0.0184), WeeklyReport::number('orders', 4, 4), WeeklyReport::number('new_customers', 3, 0)];
    $text = (string) preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((new WeeklyReportMail($facts, 'Ana'))->render())));
    expect($facts['numbers'][1])->toMatchArray(['change' => null, 'points' => -0.32])
        ->and($text)->toContain('Conversión 1,52 % ▼ 0,3 puntos')->toContain('Ventas $150.000 ▲ 50,0 %')->toContain('Pedidos 4 igual')->toContain('Clientes nuevos 3 —');

    // Al analista le llega igual, y su texto sin IA lo dice así.
    $text = WeeklyAnalyst::template(['moneda' => 'COP', 'indicadores' => [
        ['nombre' => 'Conversión', 'unidad' => 'percent', 'semana' => 0.0152, 'cambio_vs_anterior_pct' => null, 'cambio_vs_anterior_puntos' => -0.3],
        ['nombre' => 'Pedidos', 'unidad' => 'count', 'semana' => 4, 'cambio_vs_anterior_pct' => 0.0],
        ['nombre' => 'Ventas', 'unidad' => 'money', 'semana' => 150000, 'cambio_vs_anterior_pct' => 50.0],
    ]]);
    expect($text)->toContain('1,52 % (▼ 0,3 puntos frente a la semana anterior)')->toContain('4 (igual que la semana anterior)')->toContain('$150.000 (▲ 50,0 % frente a la semana anterior)');
});

it('dice qué cuenta como venta con la regla de hoy y cómo dejar de recibirlo', function () {
    $html = wmoMail($this);
    expect(strip_tags($html))->toContain('por la fecha del pago')->not->toContain('WooCommerce')
        ->and($html)->toContain('/reportes?tipo=semanal#correo');
});

it('de lo vendido por chat dice solo lo que hay, y cada dato del embudo va en su párrafo', function () {
    $facts = app(WeeklyReport::class)->facts($this->ws, $this->week);
    $chats = fn (int $ai, int $team, int $leads) => ['chats' => ['actual' => ['vendido' => $ai + $team + $leads, 'vendido_por_la_ia' => $ai, 'vendido_por_el_equipo' => $team,
        'negocios_cerrados_por_chat' => $leads, 'ventas' => 1, 'chats' => 1, 'atendidos_por_la_ia' => 0, 'resueltos_por_la_ia' => 0, 'respuestas_de_la_ia' => 0, 'minutos_ahorrados' => 0],
        'anterior' => ['vendido' => 0], 'cambio_vendido_pct' => null]];
    $render = fn (array $more) => (string) preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((new WeeklyReportMail($more + $facts, 'Ana'))->render())));

    expect($render($chats(0, 0, 6320000)))->toContain('$6.320.000 vendidos por tus chats, en clientes ganados.')->not->toContain('la IA $0')
        ->and($render($chats(50000, 0, 0)))->toContain('$50.000 vendidos por tus chats: todo lo cerró la IA.')
        ->and($render($chats(50000, 20000, 30000)))->toContain('la IA $50.000, tu equipo $20.000 y clientes ganados $30.000');

    $funnel = fn (string $source) => (new WeeklyReportMail(['leads' => [[
        'pipeline' => ['name' => 'Pacientes'], 'lost' => ['count' => 1, 'reasons' => [['reason' => 'Lo hará más adelante', 'count' => 1]]], 'stale_days' => 7,
        'stages' => [['label' => 'Nuevo', 'reached' => 3, 'previous' => 9, 'conversion' => null, 'previous_conversion' => null], ['label' => 'Contactado', 'reached' => 4, 'previous' => 7, 'conversion' => 1.333, 'previous_conversion' => 0.78]],
        'stalled' => [['label' => 'Nuevo', 'count' => 25]], 'conclusion' => ['text' => 'Llegaron 3 consultas.', 'source' => $source],
    ]]] + $facts, 'Ana'))->render();
    $html = $funnel('fallback');
    // Más personas en una etapa que en la anterior no es «133 %»: son de otras semanas.
    expect($html)->not->toContain('133 %')
        // La conclusión sin IA repite esas líneas: solo va la que escribió la IA.
        ->not->toContain('Llegaron 3 consultas.')
        ->and($funnel('ai'))->toContain('Llegaron 3 consultas.')->toContain('Escrito con IA')
        ->and(preg_match('~<p[^>]*><strong[^>]*>1 lead perdido</strong>: Lo hará más adelante \(1\)\.?</p>~u', $html))->toBe(1)
        ->and(preg_match('~<p[^>]*><strong[^>]*>Quietos más de 7 días:</strong>\s*Nuevo \(25\)\.?</p>~u', $html))->toBe(1);
});

it('reenviar una semana manda lo que ya se escribió, sin volver a pagar la IA ni ponerle las recomendaciones de hoy', function () {
    $this->ai = FakeAiGateway::install()->replyJson(['resumen' => 'Tuviste una semana tranquila.', 'por_que' => 'No hay datos para saberlo.', 'acciones' => []]);
    wmoMail($this);
    $calls = count($this->ai->requests);
    $this->inWs(fn () => Insight::query()->create(['detector_key' => 'slow_pages', 'severity' => 'critical', 'title' => 'Una de hoy', 'facts' => [], 'status' => 'new',
        'recommended_action' => ['label' => 'Haz lo de hoy', 'to' => 'analitica'], 'estimated_impact_ws' => 9000000, 'fingerprint' => Str::random(12), 'valid_until' => now()->addDays(7)]));

    $html = wmoMail($this);
    expect($calls)->toBeGreaterThan(0)->and(count($this->ai->requests))->toBe($calls)
        ->and($html)->toContain('Tuviste una semana tranquila.')->not->toContain('Una de hoy')->not->toContain('Haz lo de hoy');
    $this->actingAs($this->owner)->getJson('/api/w/'.$this->ws->publicId().'/ai/reports')->assertOk()->assertJsonPath('last_week', $this->week->toDateString());
});

it('un estimado no parece exacto', function () {
    expect(Money::estimate(7441200, 'COP'))->toBe(Money::format(7400000, 'COP'))
        ->and(Money::estimate(300000, 'COP'))->toBe(Money::format(300000, 'COP'))
        ->and(Money::estimate(null, 'COP'))->toBe(Money::format(0, 'COP'));
});
