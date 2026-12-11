<?php

use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;

/* «Descríbelo con tus palabras» en el constructor de grupos (0.33.0, revisión de módulos K15). */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->url = "/api/w/{$this->ws->publicId()}/copilot/segments";
    [$site] = $this->connectedSite($this->ws);
    app(CurrentWorkspace::class)->run($this->ws, function () use ($site) {
        foreach (['15' => 'Pinturas', '22' => 'Herramientas'] as $id => $name) {
            ProductCategory::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $site->id, 'external_id' => $id, 'name' => $name]);
        }
    });
});

function describedGroup(array $definition, array $overrides = []): array
{
    return $overrides + [
        'name' => 'Compraron pintura y no han vuelto',
        'definition_json' => json_encode($definition),
        'left_out' => [],
    ];
}

function paintNoReturn(string $category = '15'): array
{
    return ['op' => 'and', 'conditions' => [
        ['type' => 'purchase', 'scope' => 'category', 'ids' => [$category], 'operator' => 'ever', 'window' => ['kind' => 'last_days', 'days' => 365]],
        ['type' => 'purchase', 'field' => 'last_order_at', 'operator' => 'more_than_days_ago', 'value' => 90],
    ]];
}

it('arma el grupo con la categoría del catálogo y no guarda nada', function () {
    $ai = FakeAiGateway::install()->replyJson(describedGroup(paintNoReturn()));

    $res = $this->actingAs($this->owner)->postJson($this->url, ['text' => 'Los que compraron pintura este año y no han vuelto en 3 meses'])->assertOk();

    expect($res->json('name'))->toBe('Compraron pintura y no han vuelto')
        ->and($res->json('definition.op'))->toBe('and')
        ->and($res->json('definition.conditions.0'))->toMatchArray(['type' => 'purchase', 'scope' => 'category', 'ids' => ['15']])
        ->and($res->json('left_out'))->toBe([])
        ->and(app(CurrentWorkspace::class)->run($this->ws, fn () => Segment::query()->where('is_system', false)->count()))->toBe(0);
    // El modelo recibe la categoría que se parece a lo que escribió, primero.
    $context = json_decode($ai->requests[0]['request']->messages[0]['content'], true);
    expect($context['categorias'][0])->toBe(['id' => '15', 'nombre' => 'Pinturas'])
        ->and($ai->requests[0]['request']->feature)->toBe('copilot');
});

it('un árbol inválido o una categoría inventada se corrige una vez; si sigue mal, error claro', function () {
    $ai = FakeAiGateway::install()->replyJson(describedGroup(paintNoReturn('999')))->replyJson(describedGroup(paintNoReturn()));
    $this->actingAs($this->owner)->postJson($this->url, ['text' => 'Los que compraron pintura este año'])->assertOk()
        ->assertJsonPath('definition.conditions.0.ids', ['15']);
    expect($ai->requests[1]['request']->messages[2]['content'])->toContain('999');

    FakeAiGateway::install()
        ->replyJson(describedGroup(['op' => 'and', 'conditions' => [['type' => 'telepatia']]]))
        ->replyJson(describedGroup(['op' => 'and', 'conditions' => [['type' => 'purchase', 'scope' => 'product', 'ids' => ['7'], 'operator' => 'ever']]]));
    $this->actingAs($this->owner)->postJson($this->url, ['text' => 'Los que compraron el taladro azul'])
        ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'No logramos armar el grupo'));
});

it('lo que no se puede armar lo dice; si no queda nada, responde con el motivo', function () {
    FakeAiGateway::install()->replyJson(describedGroup(
        ['op' => 'and', 'conditions' => [['type' => 'chat', 'field' => 'asked_no_purchase', 'operator' => 'days', 'value' => 30]]],
        ['left_out' => ['Que tengan perro']],
    ));
    $this->actingAs($this->owner)->postJson($this->url, ['text' => 'Quienes preguntaron el precio y no compraron y tienen perro'])->assertOk()
        ->assertJsonPath('definition.conditions.0', ['type' => 'chat', 'field' => 'asked_no_purchase', 'operator' => 'days', 'value' => 30])
        ->assertJsonPath('left_out', ['Que tengan perro']);

    FakeAiGateway::install()->replyJson(describedGroup(['op' => 'and', 'conditions' => []], ['left_out' => ['El signo zodiacal']]));
    $this->actingAs($this->owner)->postJson($this->url, ['text' => 'Los clientes de signo escorpión'])
        ->assertUnprocessable()->assertJsonPath('errors.left_out', ['El signo zodiacal']);
});

it('sin IA lo dice; pide usar la IA y armar grupos', function () {
    FakeAiGateway::install()->failWith('disabled');
    $this->actingAs($this->owner)->postJson($this->url, ['text' => 'Los que compraron pintura este año'])
        ->assertStatus(503)->assertJsonPath('reason', 'disabled');

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    FakeAiGateway::install()->replyJson(describedGroup(paintNoReturn()));
    $this->actingAs($agent)->postJson($this->url, ['text' => 'Los que compraron pintura este año'])->assertForbidden();
    $this->actingAs($this->owner)->postJson($this->url, ['text' => 'corto'])->assertUnprocessable()->assertJsonValidationErrors('text');
});
