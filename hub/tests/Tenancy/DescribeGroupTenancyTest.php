<?php

use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Support\Tenancy\CurrentWorkspace;

/* «Descríbelo con tus palabras» (0.33.0, K15): el modelo solo ve las categorías del espacio de trabajo y no puede usar las de otro. */

it('no le pasa al modelo las categorías de otro espacio de trabajo ni acepta sus IDs', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $other = $this->workspaceFor($this->userWith2fa());
    [$site] = $this->connectedSite($ws, 'mia.co');
    [$otherSite] = $this->connectedSite($other, 'otra.co');
    app(CurrentWorkspace::class)->run($ws, fn () => ProductCategory::query()->create(['workspace_id' => $ws->id, 'site_id' => $site->id, 'external_id' => '15', 'name' => 'Pinturas']));
    app(CurrentWorkspace::class)->run($other, fn () => ProductCategory::query()->create(['workspace_id' => $other->id, 'site_id' => $otherSite->id, 'external_id' => '77', 'name' => 'Pinturas de la otra tienda']));

    $group = fn (string $id) => ['name' => 'Pintura', 'left_out' => [], 'definition_json' => json_encode(['op' => 'and', 'conditions' => [
        ['type' => 'purchase', 'scope' => 'category', 'ids' => [$id], 'operator' => 'ever'],
    ]])];
    $ai = FakeAiGateway::install()->replyJson($group('77'))->replyJson($group('77'));

    $this->actingAs($owner)->postJson("/api/w/{$ws->publicId()}/copilot/segments", ['text' => 'Los que compraron pinturas'])->assertUnprocessable();
    $context = json_decode($ai->requests[0]['request']->messages[0]['content'], true);
    expect(array_column($context['categorias'], 'id'))->toBe(['15']);
});
