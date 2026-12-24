<?php

use App\Domain\Api\Support\ApiContext;
use App\Domain\Api\Support\McpOAuthScopes;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Mcp\GrowthServer;
use App\Domain\Mcp\Tools\GetAgentKnowledgeTool;
use App\Domain\Mcp\Tools\UpdateAgentKnowledgeTool;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__).'/Api/ApiHelpers.php';

/*
 * 0.70.0 (docs/api-publica.md §11): desde Claude se ve y se cambia lo que sabe el agente con IA, con las reglas de
 * «Entrenar»: quien administra la bandeja lo aplica directo; quien solo la atiende, o un token sin persona, lo manda a
 * «Por revisar». Todo o nada, y una parte que cambió desde que Claude la leyó no se pisa.
 */
beforeEach(function () {
    Cache::flush();
    apiEntitlements();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Tienda de pinturas en Bogotá.', 'shipping' => 'El envío a Bogotá vale $12.000.'],
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $this->faq = ($this->in)(fn () => KnowledgeSource::query()->create(['workspace_id' => $this->ws->id, 'kind' => 'faq', 'title' => '¿Hacen envíos?',
        'question' => '¿Hacen envíos?', 'body' => 'Sí, a todo el país.', 'status' => KnowledgeSource::STATUS_READY]));
    // Simula lo que hace AuthenticateApiClient: un token del panel (sin persona) o una conexión con OAuth de `$user`.
    $this->as = function (array $scopes, ?User $user = null): void {
        [, $client] = apiToken($this->ws, $scopes, 'mcp', 'Claude');
        if ($user !== null) {
            $client->forceFill(['user_id' => $user->id])->save();
        }
        request()->attributes->set(ApiContext::ATTRIBUTE, $client);
        app(CurrentWorkspace::class)->set($this->ws);
    };
});

it('sin el alcance no ve ni cambia nada', function () {
    ($this->as)(['analytics:read']);
    GrowthServer::tool(GetAgentKnowledgeTool::class, [])->assertHasErrors(['agent:read']);
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [['op' => 'create', 'target' => 'rule', 'text' => 'Saluda.']]])->assertHasErrors(['agent:write']);
    expect(($this->in)(fn () => AgentLesson::query()->count()))->toBe(0);
});

it('lee la ficha, las preguntas frecuentes y dice si los cambios se aplican o van a revisión', function () {
    ($this->as)(['agent:read', 'agent:write'], $this->owner);
    GrowthServer::tool(GetAgentKnowledgeTool::class, [])->assertOk()
        ->assertSee(['"ref":"profile:about"', '"ref":"'.$this->faq->publicId().'"', '"editable":true', '"your_changes":"applied"', '"rule_chars":'.AgentLesson::MAX_CHARS]);
    GrowthServer::tool(GetAgentKnowledgeTool::class, ['type' => 'faq'])->assertOk()->assertDontSee('profile:about');

    ($this->as)(['agent:read']);
    GrowthServer::tool(GetAgentKnowledgeTool::class, [])->assertOk()->assertSee('"your_changes":"read_only"');
    ($this->as)(['agent:read', 'agent:write']);
    GrowthServer::tool(GetAgentKnowledgeTool::class, [])->assertOk()->assertSee('"your_changes":"review"');
});

it('quien administra la bandeja lo aplica directo: edita, crea una regla y una pregunta frecuente', function () {
    ($this->as)(['agent:read', 'agent:write'], $this->owner);
    $version = ($this->in)(fn () => KnowledgeInventory::find($this->ws, $this->faq->publicId())['version'] ?? '');

    GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [
        ['op' => 'edit', 'ref' => $this->faq->publicId(), 'version' => $version, 'text' => 'Sí, a todo el país. Llega en 2 a 5 días hábiles.'],
        ['op' => 'create', 'target' => 'rule', 'text' => 'Nunca prometas entregas el mismo día.'],
        ['op' => 'create', 'target' => 'faq', 'question' => '¿Tienen tienda física?', 'text' => 'Sí, en el barrio Chapinero.'],
    ]])->assertOk()->assertSee(['"status":"applied"', '"changes":3']);

    expect(($this->in)(fn () => $this->faq->refresh()->body))->toBe('Sí, a todo el país. Llega en 2 a 5 días hábiles.')
        ->and(($this->in)(fn () => AgentLesson::query()->sole()->lesson))->toBe('Nunca prometas entregas el mismo día.')
        ->and(($this->in)(fn () => KnowledgeSource::query()->where('kind', 'faq')->count()))->toBe(2)
        ->and(($this->in)(fn () => AgentProposal::query()->count()))->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'agent.knowledge_changed_by_mcp')->where('user_id', $this->owner->id)->exists())->toBeTrue();
});

it('es todo o nada y no pisa lo que cambió desde que Claude lo leyó', function () {
    ($this->as)(['agent:read', 'agent:write'], $this->owner);
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [
        ['op' => 'create', 'target' => 'rule', 'text' => 'Saluda por el nombre.'],
        ['op' => 'delete', 'ref' => 'kns_00000000000000000000000000'],
    ]])->assertHasErrors(['Cambio 2']);
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [
        ['op' => 'edit', 'ref' => $this->faq->publicId(), 'version' => 'vieja', 'text' => 'No, solo en Bogotá.'],
    ]])->assertHasErrors(['get_agent_knowledge']);
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [
        ['op' => 'edit', 'ref' => $this->faq->publicId(), 'text' => 'Sí, a todo el país.'],
    ]])->assertHasErrors(['Cambio 1']);
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [
        ['op' => 'create', 'target' => 'rule', 'text' => str_repeat('a', AgentLesson::MAX_CHARS + 1)],
    ]])->assertHasErrors();

    expect(($this->in)(fn () => AgentLesson::query()->count()))->toBe(0)
        ->and(($this->in)(fn () => $this->faq->refresh()->body))->toBe('Sí, a todo el país.');
});

it('sin persona, con review o con un rol que no administra la bandeja va a «Por revisar» y avisa', function () {
    // Un token del panel (sin persona).
    ($this->as)(['agent:write']);
    $change = ['changes' => [['op' => 'create', 'target' => 'rule', 'text' => 'Pide el correo para la factura electrónica.']]];
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, $change)->assertOk()->assertSee(['"status":"review"', '"already_waiting":false', 'seccion=revisar']);
    $proposal = ($this->in)(fn () => AgentProposal::query()->sole());
    expect($proposal->kind)->toBe('taught')->and($proposal->origin)->toBe('mcp')->and($proposal->status)->toBe('pending')
        ->and($proposal->title)->toContain('Nueva regla')
        ->and(($this->in)(fn () => AgentLesson::query()->count()))->toBe(0)
        ->and(Notice::query()->where('user_id', $this->owner->id)->where('kind', 'agent.knowledge')->exists())->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'agent.proposal_by_mcp')->exists())->toBeTrue();

    // Lo mismo otra vez no se repite.
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, $change)->assertOk()->assertSee('"already_waiting":true');
    expect(($this->in)(fn () => AgentProposal::query()->count()))->toBe(1);

    // Mercadeo atiende la bandeja pero no la administra.
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    ($this->as)(['agent:write'], $marketing);
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [['op' => 'create', 'target' => 'rule', 'text' => 'Ofrece la carta de colores.']]])
        ->assertOk()->assertSee('"status":"review"');

    // El dueño también puede pedir revisión.
    ($this->as)(['agent:write'], $this->owner);
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [['op' => 'create', 'target' => 'rule', 'text' => 'Despide con el nombre de la tienda.']], 'review' => true])
        ->assertOk()->assertSee('"status":"review"');
    expect(($this->in)(fn () => AgentProposal::query()->where('origin', 'mcp')->count()))->toBe(3)
        ->and(($this->in)(fn () => AgentLesson::query()->count()))->toBe(0);

    // Aplicarla en el panel funciona como las de «Entrenar».
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/agent/proposals/{$proposal->publicId()}/apply", ['option' => 0])->assertOk();
    expect(($this->in)(fn () => AgentLesson::query()->sole()->lesson))->toBe('Pide el correo para la factura electrónica.');
});

it('no deja más propuestas de Claude esperando que el tope', function () {
    ($this->as)(['agent:write']);
    for ($i = 1; $i <= AgentProposal::MAX_PENDING; $i++) {
        GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [['op' => 'create', 'target' => 'rule', 'text' => "Regla número {$i}."]]])->assertOk();
    }
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [['op' => 'create', 'target' => 'rule', 'text' => 'Una más.']]])->assertHasErrors(['Por revisar']);
});

it('Claude conectado con OAuth tiene agent:read y agent:write solo si el rol atiende la bandeja', function () {
    expect(McpOAuthScopes::forRole(WorkspaceRole::Owner))->toContain('agent:read', 'agent:write')
        ->and(McpOAuthScopes::forRole(WorkspaceRole::Marketing))->toContain('agent:read', 'agent:write')
        ->and(McpOAuthScopes::forRole(WorkspaceRole::Viewer))->not->toContain('agent:read')
        // 0.90.0: un asesor también puede conectarlo; lo que propone cambiar queda por revisar, como en «Entrenar».
        ->and(McpOAuthScopes::forRole(WorkspaceRole::Agent))->toContain('agent:read', 'agent:write');
});
