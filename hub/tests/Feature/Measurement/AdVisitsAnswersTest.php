<?php

use App\Domain\Api\Support\ApiContext;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Mcp\GrowthServer;
use App\Domain\Mcp\Tools\GetAdVisitsTool;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Tests\Support\AdVisitsFixtures;
use Tests\Support\MeasurementFixtures;

require_once dirname(__DIR__).'/Api/ApiHelpers.php';

/*
 * «¿Cuál anuncio me trae más personas que llegan?» (0.94.0, docs/diseno/para-la-agencia.md §4): lo contestan el asistente de la app y Claude o
 * ChatGPT con las mismas cifras de «Del anuncio a la venta», y nunca con las de otro negocio.
 */

uses(AdVisitsFixtures::class, MeasurementFixtures::class);

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    config(['igr.analytics.cache' => false]);
    apiEntitlements();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['currency' => 'COP', 'timezone' => 'America/Bogota'])->save();
    $this->withAds = function (Workspace $ws, string $name): void {
        $this->visitService($ws);
        $this->coveredMeta($ws);
        $this->adSpend($ws, '2026-12-03', 'C1', $name, 'AD1', 80000);
        foreach (['completed', 'completed', 'completed', 'completed', 'booked'] as $i => $status) {
            $c = $this->visitContact($ws, 'Persona '.$i);
            $this->adChat($c, 'AD1', '2026-12-03 14:00:00');
            $this->visit($c, '2026-12-03 15:00:00', ['status' => $status], $status === 'booked' ? '2026-12-20 15:00:00' : null);
        }
    };
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('el asistente consulta las citas por anuncio y responde solo con esas cifras', function () {
    ($this->withAds)($this->ws, 'Valoración gratis');
    $ai = FakeAiGateway::install()->callTool('get_ad_visits', ['from' => '2026-12-01', 'to' => '2026-12-15'])
        ->replyJson(['answer' => '«Valoración gratis» trajo 4 personas y cada una costó $20.000. Falta 1 cita por llegar a su fecha.', 'steps' => [], 'action' => ['kind' => 'none', 'prompt' => '']]);

    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/ai/assistant", ['question' => '¿Cuál anuncio me trae más personas que llegan?'])->assertCreated();
    expect($res->json('source'))->toBe('ai')->and($res->json('answer'))->toContain('$20.000')
        ->and($ai->requests[0]['tools'])->toBe(['run_metric_query', 'get_ad_visits']);

    // Una cifra que no salió de ahí no pasa.
    FakeAiGateway::install()->callTool('get_ad_visits', ['from' => '2026-12-01', 'to' => '2026-12-15'])
        ->replyJson(['answer' => 'Cada persona costó $7.777.', 'steps' => [], 'action' => ['kind' => 'none', 'prompt' => '']])
        ->replyJson(['answer' => 'Cada persona costó $6.666.', 'steps' => [], 'action' => ['kind' => 'none', 'prompt' => '']]);
    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/ai/assistant", ['question' => '¿Cuánto me cuesta cada persona?'])->assertCreated();
    expect($res->json('answer'))->not->toContain('7.777')->not->toContain('6.666');
});

it('en un negocio sin agenda el asistente no tiene esa consulta', function () {
    $ai = FakeAiGateway::install()->replyJson(['answer' => 'Lo ves en Resultados.', 'steps' => [], 'action' => ['kind' => 'none', 'prompt' => '']]);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/ai/assistant", ['question' => '¿Cómo van mis anuncios?'])->assertCreated();
    expect($ai->requests[0]['tools'])->toBe(['run_metric_query']);
});

it('Claude y ChatGPT lo consultan con el permiso de las cifras, y solo de su negocio', function () {
    $other = $this->workspaceFor($this->userWith2fa());
    ($this->withAds)($this->ws, 'Valoración gratis');
    ($this->withAds)($other, 'Campaña de otro negocio');
    $as = function (array $scopes): void {
        request()->attributes->set(ApiContext::ATTRIBUTE, apiToken($this->ws, $scopes, 'mcp', 'Claude')[1]);
        app(CurrentWorkspace::class)->set($this->ws);
    };

    $as(['analytics:read']);
    GrowthServer::tool(GetAdVisitsTool::class, ['from' => '2026-12-01', 'to' => '2026-12-15'])->assertOk()
        ->assertSee(['"visits":5', '"arrived":4', '"upcoming":1', '"cost_per_arrival":"20000.00"', 'Valoración gratis'])->assertDontSee('Campaña de otro negocio');
    GrowthServer::tool(GetAdVisitsTool::class, ['from' => '2025-01-01', 'to' => '2026-12-15'])->assertHasErrors();
    $as(['segments:read']);
    GrowthServer::tool(GetAdVisitsTool::class, [])->assertHasErrors(['analytics:read']);
});

it('sin agenda o sin citas en esos días lo dice', function () {
    request()->attributes->set(ApiContext::ATTRIBUTE, apiToken($this->ws, ['analytics:read'], 'mcp', 'Claude')[1]);
    app(CurrentWorkspace::class)->set($this->ws);
    GrowthServer::tool(GetAdVisitsTool::class, [])->assertOk()->assertSee('"bookings":false');
    $this->visitService($this->ws);
    GrowthServer::tool(GetAdVisitsTool::class, [])->assertOk()->assertSee(['"bookings":true', '"visits":0']);
});
