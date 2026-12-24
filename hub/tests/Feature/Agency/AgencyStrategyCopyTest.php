<?php

use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

/*
 * 0.31.0 (revisión de módulos A3, M22): «Copiar esta estrategia a…» lleva lo que instala una estrategia prendida
 * (flujos de la biblioteca y widgets) a otros clientes de la misma agencia, en borrador; al prenderla en el destino se
 * usa lo copiado sin duplicar. «Cliente nuevo con un kit»: el agente y las estrategias llegan al cliente recién creado,
 * todo en borrador.
 */

function agkStIn(Workspace $ws, Closure $fn): mixed
{
    return app(CurrentWorkspace::class)->run($ws, $fn);
}

/** Un cliente listo para prender estrategias: sitio conectado e importado y correo. */
function agkStReady($test, Workspace $ws, string $host): Site
{
    [$site] = $test->connectedSite($ws, $host);
    agkStIn($ws, fn () => Site::query()->whereKey($site->id)->update(['backfill_state' => json_encode(['status' => 'completed', 'entities' => []])]));
    DB::table('channel_accounts')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'channel' => 'email', 'provider' => 'ses',
        'display_name' => 'email', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $site;
}

function agkStActivate($test, $user, Workspace $ws, string $key, int $status = 200): array
{
    return $test->actingAs($user)->postJson('/api/w/'.$ws->publicId().'/strategies/'.$key.'/activate')->assertStatus($status)->json();
}

function agkStAudits(Workspace $ws, string $action): array
{
    return DB::table('audit_logs')->where('workspace_id', $ws->id)->where('action', $action)->pluck('changes')
        ->map(fn ($c) => json_decode((string) $c, true))->all();
}

beforeEach(function () {
    FakeAiGateway::install();
    $this->w = AgencyWorld::make($this);
    $w = $this->w;
    // Un tercer cliente de la misma agencia.
    $this->d = $this->workspaceFor($this->userWith2fa(), 'Ferretería Norte');
    $this->d->forceFill(['account_id' => $w->agency->id])->save();
    $this->siteA = agkStReady($this, $w->a, 'pinturas.co');
    $this->siteB = agkStReady($this, $w->b, 'cafe.co');
    agkStReady($this, $this->d, 'ferreteria.co');
    agkStActivate($this, $w->clientOwnerA, $w->a, 'welcome_popup');
    agkStActivate($this, $w->clientOwnerA, $w->a, 'abandoned_cart');
});

it('lista las estrategias prendidas del cliente con lo que se copia de cada una', function () {
    $w = $this->w;
    $list = collect($this->actingAs($w->member)->getJson($w->api($w->a, 'agency/clients/'.$w->a->publicId().'/strategies'))->assertOk()->json('strategies'));
    $popup = $list->firstWhere('key', 'welcome_popup');
    expect($list->pluck('key')->all())->toContain('welcome_popup', 'abandoned_cart')
        ->and(collect($popup['pieces'])->pluck('kind')->sort()->values()->all())->toBe(['flow', 'widget'])
        ->and($list->firstWhere('key', 'abandoned_cart')['pieces'][0]['kind'])->toBe('flow');

    // Lo que no está prendido no se copia.
    $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/strategies/copy'), ['source_workspace' => $w->a->publicId(), 'strategy' => 'winback', 'workspaces' => [$w->b->publicId()]])
        ->assertStatus(422)->assertJsonValidationErrors('strategy');
});

it('copia una estrategia a varios clientes en borrador y al prenderla usa lo copiado sin duplicar', function () {
    $w = $this->w;
    $res = $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/strategies/copy'), [
        'source_workspace' => $w->a->publicId(), 'strategy' => 'welcome_popup', 'workspaces' => [$w->b->publicId(), $this->d->publicId()],
    ])->assertOk();
    expect($res->json('results.*.ok'))->toBe([true, true])
        ->and(collect($res->json('results.0.items'))->pluck('kind')->sort()->values()->all())->toBe(['flow', 'widget'])
        ->and(implode(' ', $res->json('results.0.warnings')))->toContain('Quedó en borrador');

    foreach ([$w->b, $this->d] as $target) {
        [$widgets, $flows] = agkStIn($target, fn () => [OnsiteWidget::query()->where('kind', 'popup')->get(), Flow::query()->where('template_key', 'welcome')->get()]);
        expect($widgets)->toHaveCount(1)->and($widgets[0]->status)->toBe('draft')->and($widgets[0]->site_id)->toBeNull()
            ->and($flows)->toHaveCount(1)->and($flows[0]->status)->toBe('draft')
            // Su registro dice qué recibió, nunca de qué cliente salió (0.94.0).
            ->and(agkStAudits($target, 'agency.strategy_received')[0])->toBe(['strategy' => 'welcome_popup', 'pieces' => 2])
            // El descuento es de cada negocio: llega sin valor y se pide al prenderla (0.94.0).
            ->and($widgets[0]->coupon_config['amount'])->toBeNull()
            ->and($this->actingAs($target->is($w->b) ? $w->clientOwnerB : $w->owner)->getJson('/api/w/'.$target->publicId().'/strategies/welcome_popup')->json('discount'))->toMatchArray(['percent' => 10, 'editable' => true]);
    }
    expect(agkStAudits($w->a, 'agency.strategy_copied')[0])->toMatchArray(['strategy' => 'welcome_popup', 'to' => [$w->b->publicId(), $this->d->publicId()]]);

    // Una segunda copia no duplica lo que ya está sin prender.
    $again = $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/strategies/copy'), [
        'source_workspace' => $w->a->publicId(), 'strategy' => 'welcome_popup', 'workspaces' => [$w->b->publicId()],
    ])->assertOk();
    expect($again->json('results.0.ok'))->toBeFalse()->and($again->json('results.0.error'))->toContain('sin prender')
        ->and(agkStIn($w->b, fn () => OnsiteWidget::query()->count()))->toBe(1);

    // El dueño de B la prende: el widget y el flujo copiados se publican, sin crear otros.
    expect(agkStActivate($this, $w->clientOwnerB, $w->b, 'welcome_popup')['status'])->toBe('active');
    [$widgets, $flows] = agkStIn($w->b, fn () => [OnsiteWidget::query()->get(), Flow::query()->where('template_key', 'welcome')->get()]);
    expect($widgets)->toHaveCount(1)->and($widgets[0]->status)->toBe('active')->and($widgets[0]->site_id)->toBe($this->siteB->id)
        ->and($widgets[0]->coupon_config['amount'])->toBe('10')
        ->and($flows)->toHaveCount(1)->and($flows[0]->status)->toBe('active');

    // Prendida en el destino, otra copia se rechaza.
    $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/strategies/copy'), [
        'source_workspace' => $w->a->publicId(), 'strategy' => 'welcome_popup', 'workspaces' => [$w->b->publicId()],
    ])->assertOk()->assertJsonPath('results.0.ok', false);
});

it('cliente nuevo con un kit: el agente y las estrategias llegan en borrador, sin prender nada', function () {
    $w = $this->w;
    agkStIn($w->a, function () use ($w): void {
        AgentSettings::query()->create(['workspace_id' => $w->a->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'persona_name' => 'Lucía',
            'profile' => ['about' => 'Pinturas y lacas en Manizales.'], 'handoff_rules' => AgentSettings::defaultHandoff()]);
        app(AgentConfig::class)->publish($w->a, $w->clientOwnerA->id);
    });

    $kit = $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/kits'), [
        'source_workspace' => $w->a->publicId(), 'name' => 'Tienda de barrio', 'business' => 'store', 'agent' => true, 'strategies' => ['abandoned_cart', 'welcome_popup'],
    ])->assertCreated()->json('kit');
    expect($kit)->toMatchArray(['name' => 'Tienda de barrio', 'business' => 'store', 'agent' => true, 'source_workspace' => 'Pinturas La 14'])
        ->and($kit['strategies'])->toHaveCount(2);
    $json = (string) json_encode(AgencyTemplate::query()->where('kind', 'kit')->value('payload'));
    expect($json)->not->toContain($w->a->id)->and(preg_match('/\b[0-9A-HJKMNP-TV-Z]{26}\b/', $json))->toBe(0);

    // Los kits no se mezclan con las plantillas maestras.
    $this->actingAs($w->member)->getJson($w->api($w->a, 'agency/templates'))->assertOk()->assertJsonCount(0, 'templates');
    $this->actingAs($w->member)->getJson($w->api($w->a, 'agency/templates/'.$kit['id']))->assertNotFound();
    $this->actingAs($w->member)->getJson($w->api($w->a, 'agency/kits'))->assertOk()->assertJsonPath('kits.0.id', $kit['id']);

    $res = $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/clients'), [
        'account_id' => $w->agency->publicId(), 'name' => 'Pinturas Pereira', 'country' => 'CO', 'currency' => 'COP', 'timezone' => 'America/Bogota', 'kit_id' => $kit['id'],
    ])->assertCreated();
    expect($res->json('kit.name'))->toBe('Tienda de barrio')
        ->and(collect($res->json('kit.items'))->pluck('kind')->all())->toBe(['agent', 'strategy', 'strategy']);

    $new = Workspace::findByPublicId((string) $res->json('workspace_id'));
    agkStIn($new, function () use ($new): void {
        expect(AgentConfig::hasDraft($new->id))->toBeTrue()
            ->and(AgentConfig::draft($new->id)->settings->persona_name)->toBe('Lucía')
            ->and((bool) AgentSettings::query()->value('enabled'))->toBeFalse()
            ->and(Flow::query()->where('template_key', 'abandoned_cart')->value('status'))->toBe('draft')
            ->and(OnsiteWidget::query()->where('kind', 'popup')->value('status'))->toBe('draft')
            ->and(WorkspaceOnboarding::query()->value('business_type'))->toBe('store');
    });
    // El nombre del kit lo pone la agencia y puede nombrar a otro cliente: no queda en el registro de este (0.94.0).
    expect(agkStAudits($new, 'agency.kit_applied')[0])->toBe(['items' => 3]);

    // Quien no lo creó ni es dueño no lo borra; el dueño de la agencia sí.
    $other = $this->userWith2fa();
    $w->agency->users()->attach($other->id, ['role' => 'agency_member']);
    $this->actingAs($other)->deleteJson($w->api($w->a, 'agency/kits/'.$kit['id']))->assertForbidden();
    $this->actingAs($w->owner)->deleteJson($w->api($w->a, 'agency/kits/'.$kit['id']))->assertOk();
    expect(AgencyTemplate::query()->count())->toBe(0);
});

it('quien no ve la agencia recibe 403 y un cliente o un kit de otra agencia, 404', function () {
    $w = $this->w;
    $kit = $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/kits'), [
        'source_workspace' => $w->a->publicId(), 'name' => 'Kit', 'business' => 'both', 'agent' => false, 'strategies' => ['abandoned_cart'],
    ])->assertCreated()->json('kit.id');

    // El dueño del cliente no es de la agencia.
    $this->actingAs($w->clientOwnerA)->getJson($w->api($w->a, 'agency/clients/'.$w->a->publicId().'/strategies'))->assertForbidden();
    $this->actingAs($w->clientOwnerA)->getJson($w->api($w->a, 'agency/kits'))->assertForbidden();
    $this->actingAs($w->clientOwnerA)->postJson($w->api($w->a, 'agency/strategies/copy'), [
        'source_workspace' => $w->a->publicId(), 'strategy' => 'abandoned_cart', 'workspaces' => [$w->b->publicId()],
    ])->assertForbidden();

    // La otra agencia no ve los clientes ni los kits de esta.
    $f = $w->foreignOwner;
    $this->actingAs($f)->getJson($w->api($w->c, 'agency/clients/'.$w->a->publicId().'/strategies'))->assertNotFound();
    $this->actingAs($f)->getJson($w->api($w->c, 'agency/kits'))->assertOk()->assertJsonCount(0, 'kits');
    $this->actingAs($f)->deleteJson($w->api($w->c, 'agency/kits/'.$kit))->assertNotFound();
    $this->actingAs($f)->postJson($w->api($w->c, 'agency/clients'), [
        'account_id' => $w->foreign->publicId(), 'name' => 'Ajena 2', 'country' => 'MX', 'currency' => 'MXN', 'timezone' => 'America/Mexico_City', 'kit_id' => $kit,
    ])->assertNotFound();

    // Ni copiar hacia un cliente de otra agencia ni desde uno.
    $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/strategies/copy'), [
        'source_workspace' => $w->a->publicId(), 'strategy' => 'abandoned_cart', 'workspaces' => [$w->c->publicId()],
    ])->assertNotFound();
    $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/kits'), [
        'source_workspace' => $w->c->publicId(), 'name' => 'Robado', 'business' => 'store', 'agent' => true, 'strategies' => [],
    ])->assertNotFound();
    expect(agkStIn($w->c, fn () => Flow::query()->count()))->toBe(0)
        ->and(Workspace::query()->where('name', 'Ajena 2')->exists())->toBeFalse();
});
