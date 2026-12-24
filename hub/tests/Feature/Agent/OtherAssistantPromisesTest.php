<?php

use App\Domain\Intelligence\Ai\Agent\Actions\ExpireTeamQuestion;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpNudge;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Agent\Support\OrderCheckFixtures;

/*
 * Lo que la IA quedó de decir, con otro asistente en el número (0.87.0, docs/diseno/agente-pregunta-equipo.md §2, §3 y §8). Lo que dijo
 * él no cuenta como dicho por el negocio: el cliente igual recibe la respuesta del equipo y la novedad de su pedido. Y si él tiene el
 * chat, la IA no intenta escribir encima: queda para una persona.
 */
uses(OrderCheckFixtures::class);

const YA_SALIO = '¡Buenas noticias! Tu pedido 10683 ya salió con Servientrega, guía SV123456.';

beforeEach(function () {
    $this->setUpOrderChecks();
    $this->asked = function (): TeamQuestion {
        FakeAiGateway::install()->callTool('ask_team', $this->ask())->reply('Déjame confirmarlo con el equipo y te cuento por aquí.');
        $this->says('¿Hay talla 38 en la sede norte?');

        return $this->question();
    };
    $this->turns = fn (): int => ($this->in)(fn () => AgentTurn::query()->count());
    // Otro asistente se queda con el chat ahora.
    $this->taken = fn () => ($this->in)(fn () => Conversation::query()->whereKey($this->chat()->id)->update(['other_assistant_at' => now()]));
});

it('el otro asistente habló de lo mismo: la respuesta del equipo igual sale', function () {
    $q = ($this->asked)();
    Queue::fake([TellTeamAnswer::class]);
    $this->answer($q, 'Sí, quedan 2 pares')->assertOk();
    $this->travel(5)->seconds();
    $this->otherAssistantSays('En la sede norte no queda talla 38.');

    $ai = FakeAiGateway::install()->reply('Sí quedan 2 pares de talla 38 en la sede norte.');
    ($this->in)(fn () => (new TellTeamAnswer($this->ws->id, $q->id))->handle(app(SalesAgent::class)));
    expect(last($this->received()))->toBe('Sí quedan 2 pares de talla 38 en la sede norte.')->and($q->refresh()->outcome)->toBe('told')
        // Ni se le ofrece callarse porque «ya se lo dijo».
        ->and(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->not->toContain(FollowUpNudge::SKIP);
});

it('el otro asistente dijo que el pedido ya había salido: cuando sale de verdad, la IA igual avisa', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->travel(10)->minutes();
    $this->otherAssistantSays('Tu pedido 10683 ya salió con Servientrega, guía SV123456.');
    $this->travel(30)->minutes();
    $this->ships('shipped');
    $ai = FakeAiGateway::install()->reply(YA_SALIO);
    $this->review(7);
    expect(last($this->received()))->toBe(YA_SALIO)->and($check->refresh()->status)->toBe('told')
        ->and(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->not->toContain(FollowUpNudge::SKIP);
});

it('con el chat en manos del otro asistente no gasta una respuesta que no puede salir: queda para una persona', function () {
    // La novedad de un pedido.
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->travel(40)->minutes();
    $this->ships('shipped');
    ($this->taken)();
    $turns = ($this->turns)();
    $ai = FakeAiGateway::install()->reply('No debería salir.');
    $this->review(7);
    expect($ai->requests)->toBe([])->and($this->received())->toHaveCount(1)->and(($this->turns)())->toBe($turns)->and($check->refresh()->status)->not->toBe('pending');
});

it('con el chat en manos del otro asistente, la respuesta del equipo queda lista para una persona', function () {
    $q = ($this->asked)();
    ($this->taken)();
    $turns = ($this->turns)();
    $ai = FakeAiGateway::install()->reply('No debería salir.');
    $this->answer($q, 'Sí, quedan 2 pares')->assertOk();
    expect($ai->requests)->toBe([])->and($this->received())->toHaveCount(1)->and(($this->turns)())->toBe($turns)
        ->and($q->refresh()->outcome)->toBe('team')->and($q->outcome_reason)->toBe('taken')->and($q->answer)->toBe('Sí, quedan 2 pares');
});

it('con el chat en manos del otro asistente, lo que nadie contestó a tiempo vence sin escribirle al cliente', function () {
    $q = ($this->asked)();
    ($this->taken)();
    $this->travel(16)->minutes();
    expect(($this->in)(fn () => app(ExpireTeamQuestion::class)->handle($q)))->toBe('closed')
        ->and($q->refresh()->status)->toBe('taken')->and($this->received())->toHaveCount(1)->and($this->chat()->awaiting_since)->not->toBeNull();
});
