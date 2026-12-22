<?php

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Models\Plan;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Actions\EnforceAgentLimit;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLimits;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRouting;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * Varios agentes por función desde el estudio (0.23.0, docs/diseno/varios-agentes.md §3.7 y §4): crear desde una
 * plantilla, cambiar y borrar quedan en el borrador y atienden al publicar; pausar y reanudar son al instante; las reglas
 * de «A quién va cada chat» van en el borrador y se prueban con «Probar una situación»; el tope del plan; las versiones
 * traen agentes y reglas, y una versión de antes de la 0.23.0 deja solo el principal. Nada se ve desde otro espacio.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 15:00:00', 'UTC'));
    Cache::flush();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
});

function maApiLimit(int $agents, string $plan = 'tienda_inicio'): void
{
    app()->instance(Entitlements::class, new class($agents, $plan) implements Entitlements
    {
        public function __construct(private readonly int $agents, private readonly string $plan) {}

        public function allows(Workspace $workspace, string $module): bool
        {
            return true;
        }

        public function limit(Workspace $workspace, string $key): ?int
        {
            return $key === 'ai_agents' ? $this->agents : null;
        }

        public function planFor(Workspace $workspace): ?string
        {
            return $this->plan;
        }
    });
}

function maApiCreate($test, string $template, ?string $name = null): array
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/agent/agents", array_filter(['template' => $template, 'name' => $name]))
        ->assertCreated()->json('agent');
}

function maApiPublish($test): array
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/agent/config/publish")->assertOk()->json('version');
}

/** @return array<string, mixed> la lista de agentes (`published` = lo que atiende) */
function maApiList($test, bool $published = false): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/agent/agents".($published ? '?view=published' : ''))->assertOk()->json();
}

/** @return list<string> «tipo:clave:cambio» de lo que falta publicar */
function maApiChanges($test): array
{
    return collect($test->actingAs($test->owner)->getJson("{$test->api}/agent/config")->assertOk()->json('changes'))
        ->filter(fn (array $c) => in_array($c['kind'], ['agent', 'rule'], true))
        ->map(fn (array $c) => $c['kind'].':'.($c['kind'] === 'agent' ? $c['key'] : '').':'.$c['change'])->values()->all();
}

it('un agente de una plantilla queda en el borrador con sus reglas y atiende solo al publicar', function () {
    $agent = maApiCreate($this, 'support');
    expect($agent['key'])->toBe('soporte')->and($agent['name'])->toBe('Soporte')->and($agent['is_new'])->toBeTrue()->and($agent['status'])->toBe('active')
        ->and($agent['own']['skills']['orders'])->toBeTrue()->and($agent['own']['skills']['cart'])->toBeFalse()
        ->and($agent['own']['persona_name'])->toBeNull()
        ->and($agent['transfer'])->toMatchArray(['enabled' => true, 'to' => null]);

    $draft = maApiList($this);
    expect(collect($draft['agents'])->pluck('key')->all())->toBe(['soporte'])
        ->and(collect($draft['routing'])->pluck('agent')->unique()->all())->toBe(['soporte'])
        ->and(collect($draft['routing'])->pluck('conditions.topic')->all())->toContain('complaint')
        ->and($draft['limits'])->toMatchArray(['max' => 10, 'used' => 1])
        ->and(collect($draft['templates'])->pluck('role')->all())->toBe(['sales', 'support', 'collections', 'booking', 'blank']);
    // Lo publicado no cambia hasta publicar.
    $published = maApiList($this, true);
    expect($published['agents'])->toBe([])->and($published['routing'])->toBe([]);
    expect(maApiChanges($this))->toContain('agent:soporte:added')->toContain('rule::added');

    maApiPublish($this);
    $published = maApiList($this, true);
    expect(collect($published['agents'])->pluck('key')->all())->toBe(['soporte'])->and($published['agents'][0]['is_new'])->toBeFalse()
        ->and($published['routing'])->toBe($draft['routing']);
    expect(maApiChanges($this))->toBe([]);

    // Cambiarlo queda en el borrador; lo que rige mezcla lo suyo con lo del principal.
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/agents/soporte", ['name' => 'Soporte técnico', 'own' => ['persona_name' => 'Mateo'],
        'transfer' => ['enabled' => true, 'to' => ['main'], 'when' => 'Si quiere comprar algo nuevo']])->assertOk()
        ->assertJsonPath('agent.name', 'Soporte técnico')->assertJsonPath('agent.transfer.to', ['main']);
    expect(maApiList($this, true)['agents'][0]['name'])->toBe('Soporte')
        ->and(maApiChanges($this))->toBe(['agent:soporte:changed']);
    $show = $this->actingAs($this->owner)->getJson("{$this->api}/agent/agents/soporte")->assertOk();
    expect($show->json('effective.persona_name'))->toBe('Mateo')->and($show->json('effective.max_steps'))->toBe(6);
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/agents/no_existe")->assertNotFound();
    // La clave del principal y las reservadas no se pueden usar como nombre de ruta de un agente.
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/agents/main", ['name' => 'X'])->assertNotFound();
});

it('pausar y reanudar son al instante; borrar queda en el borrador y se puede restaurar', function () {
    maApiCreate($this, 'sales');
    maApiPublish($this);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/agents/ventas/pause")->assertOk()->assertJsonPath('agent.status', 'paused');
    expect(maApiList($this, true)['agents'][0]['status'])->toBe('paused')->and(maApiChanges($this))->toBe([]);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/agents/ventas/resume")->assertOk()->assertJsonPath('agent.status', 'active');

    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/agents/ventas")->assertOk()->assertJsonPath('agent.pending_delete', true);
    // Sigue atendiendo hasta publicar, y sus reglas salen del borrador.
    expect(collect(maApiList($this, true)['agents'])->pluck('key')->all())->toBe(['ventas'])
        ->and(maApiList($this)['routing'])->toBe([])
        ->and(maApiChanges($this))->toContain('agent:ventas:removed');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/agents/ventas/restore")->assertOk()->assertJsonPath('agent.pending_delete', false);
    expect(maApiChanges($this))->not->toContain('agent:ventas:removed');

    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/agents/ventas")->assertOk();
    maApiPublish($this);
    expect(maApiList($this, true)['agents'])->toBe([])->and(maApiList($this)['agents'])->toBe([])
        ->and(($this->in)(fn () => AgentProfile::query()->count()))->toBe(0);

    // Uno que nunca se publicó se borra del todo.
    maApiCreate($this, 'blank', 'Mayoristas');
    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/agents/mayoristas")->assertOk()->assertJsonPath('agent', null);
});

it('las reglas van al borrador, se validan y se prueban con una situación', function () {
    maApiCreate($this, 'blank', 'Pauta');
    maApiCreate($this, 'blank', 'Mayoristas');
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/routing", ['rules' => [['agent' => 'pauta', 'conditions' => ['topic' => 'custom']]]])
        ->assertStatus(422)->assertJsonValidationErrors('rules.0.conditions.topic_text');
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/routing", ['rules' => [['agent' => 'pauta', 'conditions' => ['channels' => ['telegram']]]]])
        ->assertStatus(422);

    $rules = [
        ['agent' => 'pauta', 'conditions' => ['source' => 'ad', 'channels' => ['whatsapp']]],
        ['agent' => 'mayoristas', 'conditions' => ['customer' => 'returning']],
    ];
    $saved = $this->actingAs($this->owner)->putJson("{$this->api}/agent/routing", ['rules' => $rules])->assertOk()->json('routing');
    expect(collect($saved)->pluck('agent')->all())->toBe(['pauta', 'mayoristas'])
        ->and($saved[0]['conditions'])->toMatchArray(['channels' => ['whatsapp'], 'source' => 'ad', 'customer' => 'any', 'topic' => null]);
    expect(maApiList($this, true)['routing'])->toBe([]);

    $simulate = fn (array $body) => $this->actingAs($this->owner)->postJson("{$this->api}/agent/routing/simulate", $body + ['channel' => 'whatsapp', 'hours' => 'open'])->assertOk()->json();
    expect($simulate(['source' => 'ad', 'text' => 'Hola, vi el anuncio']))->toMatchArray(['agent' => 'pauta', 'rule' => 0])
        ->and($simulate(['source' => 'ad', 'channel' => 'instagram']))->toMatchArray(['agent' => 'main'])
        ->and($simulate(['customer' => 'returning']))->toMatchArray(['agent' => 'mayoristas', 'rule' => 1]);
    // Lo publicado todavía no tiene reglas.
    expect($simulate(['source' => 'ad', 'view' => 'published'])['agent'])->toBe('main');
});

it('el plan que da más agentes cobra por lo mismo: a un negocio de servicios no se le ofrece uno de tienda', function () {
    // Un plan solo de tienda, más barato que «Pro» y con más agentes.
    Plan::query()->create(['id' => 'solo_tienda', 'name' => 'Solo tienda', 'metric' => 'orders', 'included' => 2000, 'modules' => ['inbox'],
        'limits' => ['ai_agents' => 9], 'price_usd' => 200, 'public' => true]);
    maApiLimit(2, 'tienda_crece');
    expect(AgentLimits::upgradePlan($this->ws))->toBe('Solo tienda');
    maApiLimit(0, 'servicios_inicio');
    expect(AgentLimits::upgradePlan($this->ws))->toBe('Crecimiento');
    maApiLimit(3, 'servicios_pro');
    expect(AgentLimits::upgradePlan($this->ws))->toBe('Pro');
    // Nada para servicios con más agentes: «Ver los planes», no «Pasar al plan Solo tienda».
    maApiLimit(5, 'servicios_pro');
    expect(AgentLimits::upgradePlan($this->ws))->toBeNull()
        ->and(maApiList($this)['limits']['upgrade_plan'])->toBeNull();
});

it('sin tienda, Ventas y Soporte hablan de contratar y del servicio, no de pedidos ni envíos', function () {
    DB::table('workspace_onboarding')->updateOrInsert(['workspace_id' => $this->ws->id], ['business_type' => 'services', 'created_at' => now(), 'updated_at' => now()]);
    $templates = collect(maApiList($this)['templates'])->keyBy('role');
    expect($templates['sales']['description'])->toContain('contratar')->not->toContain('enlace para pagar')
        ->and($templates['support']['description'])->not->toContain('pedidos')->not->toContain('envíos')
        ->and($templates['collections']['available'])->toBeFalse();
    maApiCreate($this, 'support');
    $support = ($this->in)(fn () => AgentProfile::query()->where('key', 'soporte')->firstOrFail());
    expect(json_encode($support->instruction_sections, JSON_UNESCAPED_UNICODE))->not->toContain('pedido')
        ->and($support->description)->toBe($templates['support']['description'])
        ->and($support->transfer['when'] ?? null)->toContain('contratar');
    // Con tienda, lo de siempre.
    DB::table('workspace_onboarding')->where('workspace_id', $this->ws->id)->update(['business_type' => 'store']);
    expect(collect(maApiList($this)['templates'])->keyBy('role')['support']['description'])->toContain('pedidos');
});

it('cada regla se lee bien en el historial y en «Probar una situación»: el tema con su verbo y sin repetir «llega»', function () {
    $names = ['ventas' => 'Ventas', 'soporte' => 'Soporte'];
    $rule = fn (array $c, string $agent = 'ventas') => AgentRouting::describe(['agent' => $agent, 'conditions' => $c], $names);
    expect($rule(['topic' => 'purchase']))->toBe('Si quiere comprar o saber precios → Ventas')
        ->and($rule(['channels' => ['web'], 'hours' => 'closed'], 'soporte'))->toBe('Si llega por chat de la web y fuera de tu horario → Soporte')
        ->and($rule(['hours' => 'open']))->toBe('Si llega en tu horario → Ventas')
        ->and($rule(['topic' => 'custom', 'topic_text' => 'devoluciones'], 'soporte'))->toBe('Si habla de devoluciones → Soporte')
        ->and($rule(['customer' => 'returning', 'topic' => 'order'], 'soporte'))->toBe('Si es un cliente que ya compró y pregunta por un pedido que ya hizo → Soporte')
        ->and(collect(AgentRouting::topics())->pluck('label')->all())->toBe(['comprar o saber precios', 'un pedido que ya hizo', 'una queja', 'pagos o cobros', 'una cita o reserva']);
});

it('el tope del plan: no deja sumar ni reanudar de más, dice el plan que da más y al bajar de plan pausa los más nuevos', function () {
    maApiLimit(1);
    maApiCreate($this, 'sales');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/agents", ['template' => 'support'])->assertStatus(422);
    expect($res->json('code'))->toBe('limit')->and($res->json('max'))->toBe(1)->and($res->json('upgrade_plan'))->toBeString();
    expect(maApiList($this)['limits'])->toMatchArray(['max' => 1, 'used' => 1]);

    // En pausa no cuenta: se puede sumar otro, pero entonces el primero no se reanuda.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/agents/ventas/pause")->assertOk();
    maApiCreate($this, 'support');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/agents/ventas/resume")->assertStatus(422)->assertJsonPath('code', 'limit');

    // Con un plan de tres, tres activos; al volver a uno, quedan en pausa los más nuevos.
    maApiLimit(3);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/agents/ventas/resume")->assertOk();
    maApiCreate($this, 'blank', 'Mayoristas');
    expect(maApiList($this)['limits']['used'])->toBe(3);
    maApiLimit(1);
    app(EnforceAgentLimit::class)->handle($this->ws);
    $status = ($this->in)(fn () => AgentProfile::query()->orderBy('position')->pluck('status', 'key')->all());
    expect($status)->toBe(['ventas' => 'active', 'soporte' => 'paused', 'mayoristas' => 'paused']);
});

it('deshacer y volver a una versión traen los agentes y las reglas; una versión sin agentes deja solo el principal', function () {
    maApiCreate($this, 'support');
    $v1 = maApiPublish($this);
    $rules = maApiList($this, true)['routing'];
    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/agents/soporte")->assertOk();
    $this->travel(1)->minutes();
    $v2 = maApiPublish($this);
    expect(maApiList($this, true)['agents'])->toBe([])->and(maApiList($this, true)['routing'])->toBe([]);

    // «Deshacer» justo después de publicar: Soporte vuelve a atender con sus reglas.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/versions/{$v2['id']}/undo")->assertOk();
    $published = maApiList($this, true);
    expect(collect($published['agents'])->pluck('key')->all())->toBe(['soporte'])->and($published['agents'][0]['status'])->toBe('active')
        ->and($published['routing'])->toBe($rules);

    // Una versión de antes de la 0.23.0 (sin agentes ni reglas) es «solo el principal».
    ($this->in)(function () use ($v1) {
        $version = AgentVersion::query()->get()->first(fn (AgentVersion $v) => $v->publicId() === $v1['id']);
        $snapshot = $version->snapshot;
        unset($snapshot['agents'], $snapshot['routing'], $snapshot['schema']);
        $version->forceFill(['snapshot' => $snapshot])->save();
    });
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/versions/{$v1['id']}/restore")->assertOk();
    expect(maApiChanges($this))->toContain('agent:soporte:removed');
    $this->travel(1)->minutes();
    maApiPublish($this);
    expect(maApiList($this, true)['agents'])->toBe([])->and(maApiList($this, true)['routing'])->toBe([]);
});

it('solo quien administra la bandeja cambia agentes y nada se ve desde otro espacio de trabajo', function () {
    maApiCreate($this, 'sales');
    maApiPublish($this);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->getJson("{$this->api}/agent/agents")->assertOk();
    $this->actingAs($agent)->postJson("{$this->api}/agent/agents", ['template' => 'support'])->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/agents/ventas/pause")->assertForbidden();
    $this->actingAs($agent)->putJson("{$this->api}/agent/routing", ['rules' => []])->assertForbidden();

    $other = $this->userWith2fa();
    $ws2 = $this->workspaceFor($other, 'Otra tienda');
    app(CurrentWorkspace::class)->run($ws2, fn () => AgentSettings::query()->create(['workspace_id' => $ws2->id, 'enabled' => true, 'default_mode' => 'auto',
        'max_steps' => 6, 'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $api2 = "/api/w/{$ws2->publicId()}";
    expect($this->actingAs($other)->getJson("{$api2}/agent/agents")->assertOk()->json('agents'))->toBe([]);
    $this->actingAs($other)->getJson("{$api2}/agent/agents/ventas")->assertNotFound();
    $this->actingAs($other)->putJson("{$api2}/agent/agents/ventas", ['name' => 'Mío'])->assertNotFound();
    $this->actingAs($other)->postJson("{$api2}/agent/agents/ventas/pause")->assertNotFound();
    $this->actingAs($other)->deleteJson("{$api2}/agent/agents/ventas")->assertNotFound();
    expect($this->actingAs($other)->getJson("{$this->api}/agent/agents")->status())->toBeIn([403, 404]);
    // Su propio agente puede llamarse igual: la clave es por espacio de trabajo.
    $this->actingAs($other)->postJson("{$api2}/agent/agents", ['template' => 'sales'])->assertCreated()->assertJsonPath('agent.key', 'ventas');
    expect(($this->in)(fn () => AgentProfile::query()->where('key', 'ventas')->value('name')))->toBe('Ventas')
        ->and(($this->in)(fn () => AgentProfile::query()->count()))->toBe(1);
});
