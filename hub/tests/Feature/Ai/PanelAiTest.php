<?php

use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Intelligence\Ai\Support\PanelAi;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Los botones de IA del panel (0.84.0): cada uno espera la respuesta dentro de su petición, en los mismos hilos que atienden
 * la bandeja. Con la IA lenta o caída no pueden dejar sin hilos a todo el hub: tienen un plazo menor que el de PHP y solo la
 * mitad de los hilos puede estar esperando a la vez.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    Queue::fake();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    config(['igr-ai.panel_requests' => 1]);
    $this->chat = ($this->in)(function () {
        AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'assist', 'max_steps' => 6,
            'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]);
        $chat = Conversation::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'contact_id' => $this->contact->id,
            'status' => 'open', 'ai_mode' => 'assist', 'last_inbound_at' => now(), 'window_expires_at' => now()->addHours(20), 'last_message_at' => now()]);
        Message::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => '¿Hacen envíos?']]);

        return $chat;
    });
    $this->suggest = fn () => $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}/suggest");
});

it('con todos los cupos tomados, «Sugerir» dice enseguida que la IA está ocupada; al soltarse uno, funciona', function () {
    $ai = FakeAiGateway::install()->reply('Sí, enviamos a todo el país.');
    $other = Cache::lock(PanelAi::KEY.'0', 60);
    expect($other->get())->toBeTrue();

    ($this->suggest)()->assertStatus(503)->assertJsonPath('message', 'La IA está atendiendo otros pedidos. Inténtalo de nuevo en unos segundos.');
    expect($ai->requests)->toBe([]);

    $other->release();
    ($this->suggest)()->assertOk()->assertJsonPath('suggestion', 'Sí, enviamos a todo el país.');
    // Al terminar la petición, el cupo queda libre.
    expect(Cache::lock(PanelAi::KEY.'0', 5)->get())->toBeTrue();
});

it('un pedido con varias llamadas ocupa un solo cupo hasta que termina', function () {
    $taken = null;
    // La primera respuesta trae un precio que no salió de ninguna parte: se le pide otra.
    FakeAiGateway::install()->reply('El envío cuesta $99.000.')->during(function () use (&$taken): void {
        $taken = ! Cache::lock(PanelAi::KEY.'0', 5)->get();
    })->reply('Sí, enviamos a todo el país.');

    ($this->suggest)()->assertOk()->assertJsonPath('suggestion', 'Sí, enviamos a todo el país.');
    expect($taken)->toBeTrue();
});

it('lo que se pide desde el panel tiene un plazo menor que el corte de PHP; lo de la cola, no', function () {
    $left = null;
    FakeAiGateway::install()->during(function () use (&$left): void {
        $left = AiDeadline::clamp(300);
    })->reply('Sí, enviamos.');
    ($this->suggest)()->assertOk();
    expect($left)->toBeGreaterThan(PanelAi::SECONDS - 10.0)->toBeLessThanOrEqual((float) PanelAi::SECONDS)
        ->and(PanelAi::SECONDS)->toBeLessThanOrEqual(50)
        ->and(AiDeadline::clamp(300))->toBe(300.0);

    // Con el cupo tomado, el agente en la cola responde igual.
    Cache::lock(PanelAi::KEY.'0', 60)->get();
    FakeAiGateway::install()->reply('Listo')->reply('Sí, enviamos.');
    expect(($this->in)(fn () => app(AiGateway::class)->generate(new AiRequest($this->ws->id, 'content', 's', [['role' => 'user', 'content' => 'Hola']])))->text)->toBe('Listo')
        ->and(($this->in)(fn () => app(ConversationAgent::class)->suggest($this->chat->fresh())))->toBe('Sí, enviamos.');
});

it('si la IA no responde, «Sugerir» dice por qué y no «no tengo una sugerencia»', function (string $reason, string $message) {
    FakeAiGateway::install()->failWith($reason);

    ($this->suggest)()->assertStatus(503)->assertJsonPath('message', $message);
})->with([
    ['provider', 'La IA no respondió esta vez (puede estar ocupada o sin conexión). Inténtalo de nuevo en un momento.'],
    ['budget', 'Este mes ya se usó todo el cupo de IA de tu plan. Vuelve el mes que viene o mejora tu plan.'],
]);

it('«Mejorar» también dice que está ocupada', function () {
    FakeAiGateway::install()->reply('Hola, claro que sí.');
    Cache::lock(PanelAi::KEY.'0', 60)->get();

    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}/improve", ['text' => 'ola claro ke si', 'mode' => 'fix'])
        ->assertStatus(503)->assertJsonPath('message', 'La IA está atendiendo otros pedidos. Inténtalo de nuevo en unos segundos.');
});

it('los cupos son la mitad de los hilos que puede usar el panel', function (?string $threads, int $slots) {
    config(['igr-ai.panel_requests' => null]);
    putenv($threads === null ? 'GROWTH_PHP_MAX_THREADS' : 'GROWTH_PHP_MAX_THREADS='.$threads);
    try {
        expect(PanelAi::limit())->toBe($slots);
    } finally {
        putenv('GROWTH_PHP_MAX_THREADS');
    }
})->with([['64', 32], ['16', 8], ['2', 1], ['1', 1], [null, 8]]);
