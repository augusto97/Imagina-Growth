<?php

use App\Domain\Intelligence\Ai\Copilot\Models\AiDraft;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * «Crear con IA» del editor de correo: el correo queda solo en el negocio de quien lo pide, con su nombre y su tipo
 * de negocio (tienda o servicios), y nadie lo pide desde un negocio ajeno.
 */

beforeEach(function () {
    foreach (['a' => 'store', 'b' => 'services'] as $k => $type) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        app(CurrentWorkspace::class)->run($ws, fn () => WorkspaceOnboarding::query()->updateOrCreate(['workspace_id' => $ws->id], ['business_type' => $type]));
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws];
    }
});

function tenancyEmailReply(): array
{
    return ['subject' => 'Novedades para ti', 'preheader' => 'Lo nuevo de este mes', 'left_out' => null, 'sections' => [
        ['type' => 'text', 'title' => null, 'text' => 'Te contamos lo nuevo.'],
        ['type' => 'whatsapp', 'text' => '¿Dudas? Escríbenos.', 'label' => 'Escribir'],
    ]];
}

it('el correo queda solo en el negocio de quien lo pide, con su nombre y su tipo de negocio', function () {
    $ai = FakeAiGateway::install()->replyJson(tenancyEmailReply())->replyJson(tenancyEmailReply());
    $api = fn (object $w) => "/api/w/{$w->ws->publicId()}/copilot/content/email";

    $id = $this->actingAs($this->a->owner)->postJson($api($this->a), ['goal' => 'Novedades del mes'])->assertOk()->json('id');
    $this->actingAs($this->b->owner)->postJson($api($this->b), ['goal' => 'Novedades del mes'])->assertOk();

    $types = fn (int $i) => array_map(fn (array $s) => $s['properties']['type']['enum'][0], $ai->requests[$i]['request']->outputSchema['properties']['sections']['items']['anyOf']);
    $pedido = fn (int $i) => json_decode($ai->requests[$i]['request']->messages[0]['content'], true)['pedido'];
    expect($pedido(0))->toMatchArray(['business' => 'Negocio a', 'vende_productos' => true, 'vende_servicios' => false])
        ->and($types(0))->toContain('products')->not->toContain('book')
        ->and($pedido(1))->toMatchArray(['business' => 'Negocio b', 'vende_productos' => false, 'vende_servicios' => true])
        ->and($types(1))->toContain('book')->not->toContain('products');

    $drafts = fn (object $w) => app(CurrentWorkspace::class)->run($w->ws, fn () => AiDraft::query()->pluck('id')->all());
    $inA = app(CurrentWorkspace::class)->run($this->a->ws, fn () => AiDraft::findByPublicId($id));
    expect($inA?->workspace_id)->toBe($this->a->ws->id)->and($drafts($this->a))->toHaveCount(1)->and($drafts($this->b))->toHaveCount(1)
        ->and(app(CurrentWorkspace::class)->run($this->b->ws, fn () => AiDraft::findByPublicId($id)))->toBeNull()
        ->and(AiDraft::query()->withoutGlobalScopes()->whereIn('workspace_id', [$this->a->ws->id, $this->b->ws->id])->count())->toBe(2);
});

it('nadie pide un correo desde un negocio ajeno ni sin permiso para usar la IA', function () {
    $ai = FakeAiGateway::install()->replyJson(tenancyEmailReply());
    $api = "/api/w/{$this->a->ws->publicId()}/copilot/content/email";

    $this->actingAs($this->b->owner)->postJson($api, ['goal' => 'Novedades del mes'])->assertNotFound();
    $viewer = $this->addMember($this->a->ws, WorkspaceRole::Viewer, twoFactor: true);
    $this->actingAs($viewer)->postJson($api, ['goal' => 'Novedades del mes'])->assertForbidden();

    expect($ai->requests)->toBe([])
        ->and(AiDraft::query()->withoutGlobalScopes()->whereIn('workspace_id', [$this->a->ws->id, $this->b->ws->id])->count())->toBe(0);
});
