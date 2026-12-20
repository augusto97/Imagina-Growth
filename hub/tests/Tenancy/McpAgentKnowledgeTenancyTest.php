<?php

use App\Domain\Api\Support\ApiContext;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Mcp\GrowthServer;
use App\Domain\Mcp\Tools\GetAgentKnowledgeTool;
use App\Domain\Mcp\Tools\UpdateAgentKnowledgeTool;
use App\Support\Tenancy\CurrentWorkspace;

require_once dirname(__DIR__).'/Feature/Api/ApiHelpers.php';

/*
 * Lo que sabe el agente desde Claude (0.70.0, hub/CLAUDE.md §4): una conexión MCP solo ve y cambia lo de su espacio de
 * trabajo. La «ref» de una pregunta frecuente de otro negocio no existe, y la persona de otro negocio no aplica nada.
 */
beforeEach(function () {
    apiEntitlements();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $faq = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            AgentSettings::query()->create(['workspace_id' => $ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
                'profile' => ['about' => "Tienda {$k}."], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]);

            return KnowledgeSource::query()->create(['workspace_id' => $ws->id, 'kind' => 'faq', 'title' => "Pregunta {$k}", 'question' => "Pregunta {$k}",
                'body' => "Respuesta secreta {$k}.", 'status' => KnowledgeSource::STATUS_READY]);
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'faq' => $faq];
    }
});

it('una conexión MCP no ve ni cambia lo que sabe el agente de otro negocio', function () {
    // La conexión es del dueño de B, en el espacio de trabajo A: no es miembro, así que no aplica nada.
    [, $client] = apiToken($this->a->ws, ['agent:read', 'agent:write'], 'mcp', 'Claude');
    $client->forceFill(['user_id' => $this->b->owner->id])->save();
    request()->attributes->set(ApiContext::ATTRIBUTE, $client);
    app(CurrentWorkspace::class)->set($this->a->ws);

    GrowthServer::tool(GetAgentKnowledgeTool::class, [])->assertOk()
        ->assertSee($this->a->faq->publicId())->assertDontSee($this->b->faq->publicId())->assertDontSee('Respuesta secreta b')
        ->assertSee('"your_changes":"review"');
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [['op' => 'delete', 'ref' => $this->b->faq->publicId()]]])->assertHasErrors(['No existe']);
    GrowthServer::tool(UpdateAgentKnowledgeTool::class, ['changes' => [['op' => 'edit', 'ref' => $this->a->faq->publicId(), 'text' => 'Otra respuesta.']]])
        ->assertOk()->assertSee('"status":"review"');

    expect(app(CurrentWorkspace::class)->run($this->b->ws, fn () => KnowledgeSource::query()->whereKey($this->b->faq->id)->value('body')))->toBe('Respuesta secreta b.')
        ->and(app(CurrentWorkspace::class)->run($this->a->ws, fn () => KnowledgeSource::query()->whereKey($this->a->faq->id)->value('body')))->toBe('Respuesta secreta a.')
        ->and(app(CurrentWorkspace::class)->run($this->b->ws, fn () => AgentProposal::query()->count()))->toBe(0)
        ->and(app(CurrentWorkspace::class)->run($this->a->ws, fn () => AgentProposal::query()->count()))->toBe(1);
});
