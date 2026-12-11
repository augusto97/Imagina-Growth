<?php

use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Copilot\Support\CopilotIdeas;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/*
 * Ideas de «Crear con IA» con tus números (0.34.0, revisión de módulos M13): cuántas personas hay en los grupos del
 * sistema y la próxima fecha comercial, sin IA ni datos de personas. Fechas fijas: no depende del día en que corre.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    $this->sizes = function (array $sizes) {
        app(CurrentWorkspace::class)->run($this->ws, function () use ($sizes) {
            foreach ($sizes as $key => $n) {
                Segment::query()->where('system_key', $key)->update(['member_count' => $n, 'last_computed_at' => now()]);
            }
        });
    };
});

it('arma las ideas de la tienda con el tamaño de sus grupos, los más grandes primero y sin los grupos chicos', function () {
    ($this->sizes)(['rfm_at_risk' => 120, 'rfm_cant_lose' => 30, 'rfm_champions' => 40, 'rfm_hibernating' => 3, 'one_order_60d' => 300, 'abandoned_cart_7d' => 12, 'vip_no_purchase_90d' => 4]);
    // Una fecha sin calendario cerca: solo los grupos.
    $ideas = app(CurrentWorkspace::class)->run($this->ws, fn () => CopilotIdeas::for($this->ws->fresh(), CarbonImmutable::parse('2026-07-20', 'America/Bogota')));
    $plain = array_values(array_filter($ideas, fn ($i) => $i['key'] !== 'moment'));

    expect($plain)->toBe([
        ['kind' => 'campaign', 'key' => 'at_risk', 'facts' => ['count' => 150]],
        ['kind' => 'campaign', 'key' => 'champions', 'facts' => ['count' => 40]],
        ['kind' => 'flow', 'key' => 'second_purchase', 'facts' => ['count' => 300]],
        ['kind' => 'flow', 'key' => 'abandoned_cart', 'facts' => ['count' => 12]],
    ]);
});

it('no propone recuperar carritos si ya hay una automatización de carrito abandonado activa', function () {
    ($this->sizes)(['abandoned_cart_7d' => 25]);
    app(CurrentWorkspace::class)->run($this->ws, fn () => Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Carrito', 'status' => Flow::ACTIVE, 'trigger' => ['type' => 'event', 'event' => 'cart.abandoned', 'filters' => []]]));

    $ideas = app(CurrentWorkspace::class)->run($this->ws, fn () => CopilotIdeas::for($this->ws->fresh(), CarbonImmutable::parse('2026-07-20', 'America/Bogota')));
    expect(array_column($ideas, 'key'))->not->toContain('abandoned_cart');
});

it('pone primero la próxima fecha comercial que todavía se alcanza a preparar, con los días que faltan', function () {
    $today = CarbonImmutable::parse('2026-12-01', 'America/Bogota');
    $ideas = app(CurrentWorkspace::class)->run($this->ws, fn () => CopilotIdeas::for($this->ws->fresh(), $today));

    expect($ideas[0]['key'])->toBe('moment')
        ->and($ideas[0]['kind'])->toBe('campaign')
        ->and($ideas[0]['facts']['moment'])->toBeString()->not->toBe('')
        ->and($ideas[0]['facts']['send_on'] >= '2026-12-01')->toBeTrue()
        ->and($ideas[0]['facts']['days'])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(CopilotIdeas::MOMENT_DAYS);
    // Como mucho tres de cada tipo.
    expect(count(array_filter($ideas, fn ($i) => $i['kind'] === 'campaign')))->toBeLessThanOrEqual(CopilotIdeas::PER_KIND);
});

it('a un negocio de servicios le propone sobre sus interesados y sus citas', function () {
    $this->ws->forceFill(['vertical' => 'health'])->save();
    ($this->sizes)(['leads_open' => 18, 'appointment_no_show' => 7, 'rfm_at_risk' => 500]);

    $ideas = app(CurrentWorkspace::class)->run($this->ws, fn () => CopilotIdeas::for($this->ws->fresh(), CarbonImmutable::parse('2026-07-20', 'America/Bogota')));
    $keys = array_column(array_filter($ideas, fn ($i) => $i['key'] !== 'moment'), 'key');
    expect($keys)->toBe(['leads_open', 'no_show']);
});

it('GET copilot/ideas: con useAi; quien no usa la IA no las ve', function () {
    ($this->sizes)(['rfm_champions' => 9]);
    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/copilot/ideas")->assertOk();
    expect(collect($res->json('data'))->firstWhere('key', 'champions'))->toBe(['kind' => 'campaign', 'key' => 'champions', 'facts' => ['count' => 9]]);

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->getJson("/api/w/{$this->ws->publicId()}/copilot/ideas")->assertForbidden();
});
