<?php

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Strategies\Queries\PendingSteps;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * Las estrategias dentro de las pantallas (0.20.0, docs/diseno/enfoque-v3.md §2.2 y §2.3):
 *
 * - En Conversaciones y Clientes, la que más ayuda por puesto (seguimiento y cobro; recompra y recuperar), sin las
 *   prendidas, las de «Para hoy» ni las que la persona descartó con «Ahora no».
 * - En cada herramienta, lo que le falta a cada estrategia prendida que la usa, con su arreglo.
 */

beforeEach(function () {
    FakeAiGateway::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));
    $this->strategyWorld();
});

function sectionStrategies($test, string $section, $user = null, $ws = null): array
{
    $ws ??= $test->ws;

    return $test->actingAs($user ?? $test->owner)->getJson("/api/w/{$ws->publicId()}/sections/{$section}/strategies")->assertOk()->json();
}

function pendingSteps($test, string $screen, $user = null): array
{
    return $test->actingAs($user ?? $test->owner)->getJson("/api/w/{$test->ws->publicId()}/strategies/pending-steps?screen={$screen}")->assertOk()->json('data');
}

function sectionActivate($test, string $key): void
{
    $test->actingAs($test->owner)->postJson($test->strategies("/{$key}/activate"))->assertOk();
}

it('Conversaciones de una tienda: cobrar lo pendiente; Clientes: recompra y recuperar a quien se va', function () {
    $conversations = sectionStrategies($this, 'conversations');
    expect($conversations['section'])->toBe('conversations')->and($conversations['currency'])->toBe('COP')
        ->and(collect($conversations['data'])->pluck('key', 'slot')->all())->toMatchArray(['collect' => 'payment_pending'])
        ->and(collect($conversations['data'])->pluck('key'))->not->toContain('service_lead')
        ->and($conversations['data'][0])->toHaveKeys(['name', 'promise', 'status', 'potential', 'requirements', 'abilities']);

    $customers = sectionStrategies($this, 'customers');
    expect(collect($customers['data'])->pluck('key', 'slot')->all())->toBe(['buy_again' => 'replenishment', 'win_back' => 'winback']);
});

it('un negocio de servicios ve responder y hacer seguimiento a cada contacto', function () {
    DB::table('sites')->where('id', $this->site->id)->update(['platform' => 'wordpress']);
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/onboarding", ['vertical' => 'professional'])->assertOk();
    $res = sectionStrategies($this, 'conversations');
    expect(collect($res['data'])->pluck('key', 'slot')->all())->toBe(['follow_up' => 'service_lead'])
        ->and(collect($res['data'])->pluck('key'))->not->toContain('payment_pending');
});

it('no repite las activas ni lo que ya está en «Para hoy»: pasa a la siguiente del puesto', function () {
    // Un hallazgo que pide prender el cobro de pagos pendientes lo pone en «Para hoy».
    DB::table('insights')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'detector_key' => 'essential_flow_inactive', 'severity' => 'warning',
        'title' => 'Sin el cobro de pagos pendientes', 'facts' => json_encode([]), 'estimated_impact_ws' => 300000, 'status' => 'new',
        'recommended_action' => json_encode(['kind' => 'activate_flow', 'payload' => ['library_key' => 'payment_pending'], 'to' => 'flujos']), 'created_at' => now(), 'updated_at' => now()]);
    $today = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json('today');
    expect(array_column(array_column([...$today['points'], ...$today['more']], 'fix'), 'to'))->toContain('estrategias/payment_pending');
    expect(collect(sectionStrategies($this, 'conversations')['data'])->pluck('key', 'slot')->all())->toMatchArray(['collect' => 'abandoned_checkout']);

    // Prendida, ya no se sugiere: el puesto queda vacío y no se muestra nada.
    sectionActivate($this, 'abandoned_checkout');
    expect(collect(sectionStrategies($this, 'conversations')['data'])->pluck('slot'))->not->toContain('collect');

    sectionActivate($this, 'replenishment');
    sectionActivate($this, 'winback');
    expect(collect(sectionStrategies($this, 'customers')['data'])->pluck('key', 'slot')->all())->toBe(['buy_again' => 'second_purchase']);
});

it('en Automatizaciones, tres sugeridas con lo que está en juego: recuperar, que vuelvan a comprar y cuidar (0.34.0 M8)', function () {
    $res = sectionStrategies($this, 'automations');
    expect($res['section'])->toBe('automations')
        ->and(collect($res['data'])->pluck('slot')->all())->toBe(['recover', 'buy_again', 'keep'])
        ->and(collect($res['data'])->pluck('key', 'slot')->all())->toMatchArray(['recover' => 'abandoned_cart', 'buy_again' => 'second_purchase'])
        ->and($res['data'][0])->toHaveKeys(['name', 'promise', 'status', 'potential']);

    // Aquí sí se sugiere lo que está en «Para hoy»: esta pantalla es donde se prende.
    DB::table('insights')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'detector_key' => 'essential_flow_inactive', 'severity' => 'warning',
        'title' => 'Sin carritos', 'facts' => json_encode([]), 'estimated_impact_ws' => 300000, 'status' => 'new',
        'recommended_action' => json_encode(['kind' => 'activate_flow', 'payload' => ['library_key' => 'abandoned_cart'], 'to' => 'flujos']), 'created_at' => now(), 'updated_at' => now()]);
    expect(collect(sectionStrategies($this, 'automations')['data'])->pluck('key', 'slot')->all())->toMatchArray(['recover' => 'abandoned_cart']);

    // Prendida o descartada, pasa a la siguiente del puesto.
    sectionActivate($this, 'abandoned_cart');
    expect(collect(sectionStrategies($this, 'automations')['data'])->pluck('key', 'slot')->all())->not->toMatchArray(['recover' => 'abandoned_cart']);
    $recover = collect(sectionStrategies($this, 'automations')['data'])->firstWhere('slot', 'recover')['key'];
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/sections/automations/strategies/{$recover}/dismiss")->assertOk();
    expect(collect(sectionStrategies($this, 'automations')['data'])->pluck('key'))->not->toContain($recover)->not->toContain('abandoned_cart');
    $this->actingAs($this->owner)->deleteJson("/api/w/{$this->ws->publicId()}/sections/automations/strategies/{$recover}/dismiss")->assertOk();
    expect(collect(sectionStrategies($this, 'automations')['data'])->pluck('key'))->toContain($recover);
});

it('«Ahora no» es por persona y por 30 días, y «Deshacer» la devuelve', function () {
    $api = "/api/w/{$this->ws->publicId()}/sections/customers/strategies/replenishment/dismiss";
    $res = $this->actingAs($this->owner)->postJson($api)->assertOk()->json();
    expect(now()->diffInDays(CarbonImmutable::parse($res['until'])))->toEqualWithDelta(30, 0.01)
        ->and(collect(sectionStrategies($this, 'customers')['data'])->pluck('key', 'slot')->all())->toBe(['buy_again' => 'second_purchase', 'win_back' => 'winback']);

    // Otra persona del equipo la sigue viendo; y descartarla en Clientes no la quita de «Para hoy» ni de otra sección.
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    expect(collect(sectionStrategies($this, 'customers', $marketing)['data'])->pluck('key'))->toContain('replenishment')
        ->and(DB::table('home_dismissals')->where('item_key', 'section:customers:replenishment')->count())->toBe(1);

    $this->actingAs($this->owner)->deleteJson($api)->assertOk();
    expect(collect(sectionStrategies($this, 'customers')['data'])->pluck('key'))->toContain('replenishment');

    // Pasados los 30 días vuelve sola.
    $this->actingAs($this->owner)->postJson($api)->assertOk();
    DB::table('home_dismissals')->where('workspace_id', $this->ws->id)->update(['until' => now()->subMinute()]);
    expect(collect(sectionStrategies($this, 'customers')['data'])->pluck('key'))->toContain('replenishment');

    // Solo secciones y estrategias que existen.
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/sections/customers/strategies/no_existe/dismiss")->assertNotFound();
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/sections/settings/strategies")->assertNotFound();
    // Un agente de la bandeja no ve estrategias.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson("/api/w/{$this->ws->publicId()}/sections/conversations/strategies")->assertForbidden();
});

it('lo de un negocio no cambia lo que ve otro', function () {
    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other, 'Otro');
    $this->channel('email', 'active', $otherWs->id);
    [$otherSite] = $this->connectedSite($otherWs, 'otra.co');
    DB::table('sites')->where('id', $otherSite->id)->update(['backfill_state' => json_encode(['status' => 'completed', 'entities' => []])]);

    // Este negocio prende la recompra y descarta recuperar clientes; el otro sigue viendo las dos.
    sectionActivate($this, 'replenishment');
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/sections/customers/strategies/winback/dismiss")->assertOk();
    expect(collect(sectionStrategies($this, 'customers', $other, $otherWs)['data'])->pluck('key', 'slot')->all())->toBe(['buy_again' => 'replenishment', 'win_back' => 'winback'])
        ->and(collect(sectionStrategies($this, 'customers')['data'])->pluck('key'))->not->toContain('replenishment')->not->toContain('winback');
    // Nadie descarta ni ve en un negocio ajeno: para quien no es del equipo, ese negocio no existe.
    $this->actingAs($other)->postJson("/api/w/{$this->ws->publicId()}/sections/customers/strategies/winback/dismiss")->assertNotFound();
    $this->actingAs($other)->getJson("/api/w/{$this->ws->publicId()}/strategies/pending-steps?screen=flows")->assertNotFound();
});

it('dentro de Automatizaciones: las plantillas de WhatsApp que faltan y, si el correo se cae, eso primero', function () {
    $this->channel('whatsapp');
    sectionActivate($this, 'abandoned_cart');
    $steps = pendingSteps($this, 'flows');
    expect($steps)->toHaveCount(1)
        ->and($steps[0])->toMatchArray(['strategy' => 'abandoned_cart', 'name' => 'Recupera carritos abandonados', 'kind' => 'requirement', 'code' => 'wa_templates',
            'action' => 'Ver plantillas', 'to' => 'canales/plantillas-whatsapp', 'tone' => 'info'])
        ->and($steps[0]['title'])->toContain('salen por correo');
    // No sale en una herramienta que la estrategia no usa, ni lo que no está prendido.
    expect(pendingSteps($this, 'loyalty'))->toBe([]);

    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'email')->update(['status' => 'error']);
    $steps = pendingSteps($this, 'flows');
    expect($steps[0])->toMatchArray(['strategy' => 'abandoned_cart', 'kind' => 'problem', 'code' => 'channel_down', 'action' => 'Revisar la conexión', 'to' => 'canales', 'tone' => 'warning']);

    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/strategies/pending-steps?screen=nada")->assertUnprocessable();

    // Otro negocio no ve los pasos de este.
    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other, 'Otro');
    expect($this->actingAs($other)->getJson("/api/w/{$otherWs->publicId()}/strategies/pending-steps?screen=flows")->assertOk()->json('data'))->toBe([]);
});

it('dentro de Puntos: el flujo de apoyo que no se pudo prender, con lo que le falta', function () {
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->delete();
    $this->channel('whatsapp');
    sectionActivate($this, 'loyalty_points');
    $steps = pendingSteps($this, 'loyalty');
    expect($steps)->toHaveCount(1)
        ->and($steps[0])->toMatchArray(['strategy' => 'loyalty_points', 'kind' => 'part', 'code' => 'wa_templates', 'to' => 'canales/plantillas-whatsapp', 'tone' => 'info'])
        ->and($steps[0]['title'])->toStartWith('«');
});

it('las pantallas con paso pendiente son las de la SPA (PendingScreen en features/strategies/types.ts)', function () {
    expect(PendingSteps::screens())->toEqualCanonicalizing(['flows', 'onsite', 'loyalty', 'referrals', 'reviews', 'watches', 'quotes', 'agent', 'inbox', 'measurement', 'agenda', 'leads'])
        // La bandeja es un lienzo sin el aviso: la asignación también sale en el estudio del agente.
        ->and(PendingSteps::screensOf(StrategyRegistry::find('inbox_assignment')))->toBe(['inbox', 'agent'])
        ->and(PendingSteps::screensOf(StrategyRegistry::find('abandoned_cart')))->toBe(['flows']);
});

it('en el estudio del agente no repite que la IA no está disponible: la página ya lo avisa', function () {
    $this->channel('whatsapp');
    sectionActivate($this, 'ai_sales_agent');
    FakeAiGateway::install()->enabled = false;

    // La estrategia sí tiene el problema (en Estrategias se ve), pero el estudio ya muestra «El agente no puede responder
    // todavía»: arriba no sale otra vez.
    $catalog = $this->actingAs($this->owner)->getJson($this->strategies('/ai_sales_agent'))->assertOk()->json();
    expect(json_encode($catalog))->toContain('ai_unavailable');
    expect(collect(pendingSteps($this, 'agent'))->pluck('code')->all())->not->toContain('ai_unavailable')->not->toContain('ai');
});
