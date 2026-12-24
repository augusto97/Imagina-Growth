<?php

use App\Domain\Intelligence\Ai\Agent\Actions\GroupAgentFrictions;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Support\Tenancy\CurrentWorkspace;
use Tests\Feature\Agent\Support\FrictionFixtures;

uses(FrictionFixtures::class);

/*
 * «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6, hub/CLAUDE.md §4): lo que un negocio no supo responder no se junta, no se
 * cuenta, no se ve, no se contesta ni se prueba desde otro.
 */
beforeEach(function () {
    foreach (['a' => 3, 'b' => 4] as $k => $chats) {
        $this->setUpFrictions();
        for ($i = 0; $i < $chats; $i++) {
            $this->passed($this->chatOf(), '¿Cuánto se demora el envío?', $k === 'a' ? 'De 3 a 5 días.' : 'De 20 a 30 días.', query: 'tiempo de entrega');
        }
        $this->{$k} = ['owner' => $this->owner, 'ws' => $this->ws, 'api' => $this->api];
    }
    FakeAiGateway::install()->enabled = false;
    foreach (['a', 'b'] as $k) {
        app(CurrentWorkspace::class)->run($this->{$k}['ws'], fn () => app(GroupAgentFrictions::class)->handle($this->{$k}['ws']));
        $this->{$k}['question'] = app(CurrentWorkspace::class)->run($this->{$k}['ws'], fn () => AgentQuestion::query()->sole());
    }
});

it('cada negocio cuenta sus chats y ve lo que respondió su equipo', function () {
    foreach (['a' => [3, 'De 3 a 5 días.'], 'b' => [4, 'De 20 a 30 días.']] as $k => [$chats, $answer]) {
        $data = $this->actingAs($this->{$k}['owner'])->getJson("{$this->{$k}['api']}/agent/frictions")->assertOk()->json('data');
        expect($data)->toHaveCount(1)->and($data[0]['id'])->toBe($this->{$k}['question']->publicId())->and($data[0]['count'])->toBe($chats)->and($data[0]['question']['proposed_answer'])->toBe($answer);
        $list = $this->actingAs($this->{$k}['owner'])->getJson("{$this->{$k}['api']}/agent/frictions/{$data[0]['id']}/chats")->assertOk()->json();
        expect($list['total'])->toBe($chats)->and($list['data'])->toHaveCount($chats);
    }
    // Un turno del otro que quedara apuntando a esta pregunta tampoco se cuenta ni se ve.
    AgentTurn::withoutWorkspaceScope()->where('workspace_id', $this->b['ws']->id)->toBase()->update(['friction_id' => $this->a['question']->id]);
    expect($this->actingAs($this->a['owner'])->getJson("{$this->a['api']}/agent/frictions")->json('data.0.count'))->toBe(3)
        ->and($this->actingAs($this->a['owner'])->getJson("{$this->a['api']}/agent/frictions/{$this->a['question']->publicId()}/chats")->json('total'))->toBe(3);
});

it('no se ven sus chats, ni se contesta, ni se prueba lo de otro negocio', function () {
    $theirs = $this->b['question']->publicId();
    app(CurrentWorkspace::class)->run($this->b['ws'], fn () => $this->b['question']->forceFill(['status' => 'answered', 'answer' => 'De 20 a 30 días.', 'saved_as' => 'lesson', 'answered_at' => now()])->save());
    foreach (["{$this->a['api']}/agent/frictions/{$theirs}/chats", "{$this->a['api']}/agent/frictions/{$theirs}/check", "{$this->b['api']}/agent/frictions", "{$this->b['api']}/agent/frictions/{$theirs}/chats",
        "{$this->b['api']}/agent/frictions/{$theirs}/check"] as $url) {
        $this->actingAs($this->a['owner'])->getJson($url)->assertNotFound();
    }
    $ai = FakeAiGateway::install();
    foreach (["{$this->a['api']}/agent/frictions/{$theirs}/check", "{$this->b['api']}/agent/frictions/{$theirs}/check"] as $url) {
        $this->actingAs($this->a['owner'])->postJson($url)->assertNotFound();
    }
    $this->actingAs($this->a['owner'])->postJson("{$this->a['api']}/agent/questions/{$theirs}/answer", ['answer' => 'Hola', 'save_as' => 'faq'])->assertNotFound();
    expect($ai->requests)->toBe([])->and(AgentTestCase::withoutWorkspaceScope()->count())->toBe(0);
});
