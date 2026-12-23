<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\WatchUnansweredChat;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Jobs\RecoverAiChats;
use App\Domain\Intelligence\Ai\Agent\Jobs\SendAgentFollowUp;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\InterruptedTurns;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/*
 * La IA que se recupera (0.77.0): una respuesta que quedó a mitad se vuelve a intentar sin repetir lo que ya salió;
 * agotados los intentos, el chat pasa a una persona; una caída de la IA avisa sin apagarla en el chat y, cuando vuelve,
 * responde los que nadie tomó; y «Devolver a la IA» sirve para varios chats a la vez.
 */
beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001']));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'attention' => AgentSettings::defaultAttention(), 'discount_rules' => ['enabled' => false]]));
    $this->dispatcher = FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->chat = recoveryChat($this, 'Ana');
});

/** @param array<string, mixed> $attributes */
function recoveryChat($test, string $name, array $attributes = []): Conversation
{
    return ($test->in)(function () use ($test, $name, $attributes) {
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'phone' => '+57300'.random_int(1000000, 9999999)]);

        return Conversation::query()->create($attributes + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->account->id,
            'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now(), 'awaiting_since' => now()])->refresh();
    });
}

function recoveryInbound($test, Conversation $chat, string $text = '¿Tienen envío a Pereira?'): Message
{
    return ($test->in)(fn () => Message::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $chat->contact_id, 'channel_account_id' => $test->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
        'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $chat->id,
    ]));
}

function recoveryRun($test, Conversation $chat, Message $inbound): void
{
    ($test->in)(fn () => (new RunConversationAgent($test->ws->id, $chat->id, $inbound->id))->handle(app(ConversationAgent::class)));
}

/** Un turno que se quedó a mitad: como lo deja un proceso que muere (sin `latency_ms`). */
function recoveryDeadTurn($test, Conversation $chat, Message $inbound): AgentTurn
{
    return ($test->in)(fn () => AgentTurn::query()->create(['workspace_id' => $test->ws->id, 'conversation_id' => $chat->id, 'inbound_message_id' => $inbound->id, 'mode' => 'auto', 'status' => 'failed']));
}

function recoveryTexts($test): array
{
    return array_map(fn ($m) => (string) $m->context['text'], $test->dispatcher->dispatched);
}

function recoveryHandoffs($test): int
{
    return ($test->in)(fn () => Notice::query()->where('kind', 'conversation.handoff')->where('user_id', $test->owner->id)->count());
}

it('un turno que quedó a mitad se vuelve a intentar: el cliente recibe su respuesta una sola vez', function () {
    $inbound = recoveryInbound($this, $this->chat);
    $dead = recoveryDeadTurn($this, $this->chat, $inbound);
    FakeAiGateway::install()->reply('Sí, enviamos a Pereira.');

    recoveryRun($this, $this->chat, $inbound);
    expect(recoveryTexts($this))->toBe(['Sí, enviamos a Pereira.'])->and($dead->fresh()->handoff_reason)->toBe(InterruptedTurns::REASON);
    // El reintento de un trabajo que sí terminó no hace nada.
    recoveryRun($this, $this->chat, $inbound);
    expect($this->dispatcher->dispatched)->toHaveCount(1);
});

it('si la respuesta alcanzó a salir antes de que el proceso muriera, no se repite y el chat la muestra', function () {
    $inbound = recoveryInbound($this, $this->chat);
    $dead = recoveryDeadTurn($this, $this->chat, $inbound);
    $sent = ($this->in)(fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->chat->contact_id, 'channel_account_id' => $this->account->id, 'channel' => 'whatsapp',
        'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'idempotency_key' => 'agent:'.$dead->id, 'payload' => ['text' => 'Sí, enviamos.']]));
    $ai = FakeAiGateway::install();

    recoveryRun($this, $this->chat, $inbound);
    expect($ai->requests)->toBe([])->and($this->dispatcher->dispatched)->toBe([])
        ->and($dead->fresh()->status)->toBe('replied')->and($dead->fresh()->reply_message_id)->toBe($sent->id)
        ->and($sent->fresh()->conversation_id)->toBe($this->chat->id)->and($this->chat->fresh()->awaiting_since)->toBeNull();
});

it('agotados los intentos, el chat pasa a una persona con su motivo y la IA sigue con lo que llegue', function () {
    $inbound = recoveryInbound($this, $this->chat);
    recoveryDeadTurn($this, $this->chat, $inbound);
    $job = new RunConversationAgent($this->ws->id, $this->chat->id, $inbound->id);
    $job->failed(new RuntimeException('El proceso murió'));

    $chat = $this->chat->fresh();
    expect($chat->ai_hold)->toBe('handoff')->and($chat->handoff_reason)->toBe(RunConversationAgent::GAVE_UP)->and($chat->ai_mode)->toBe('auto')
        ->and(recoveryHandoffs($this))->toBe(1)
        ->and(($this->in)(fn () => Notice::query()->where('kind', 'conversation.handoff')->sole()->body))->toContain('La IA no pudo terminar su respuesta');
    $job->failed(null);
    expect(recoveryHandoffs($this))->toBe(1);

    // Si alguien del equipo ya respondió, no hay nada que pasar.
    $other = recoveryChat($this, 'Luis');
    $asked = recoveryInbound($this, $other);
    ($this->in)(fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $other->contact_id, 'conversation_id' => $other->id, 'channel_account_id' => $this->account->id,
        'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'payload' => ['text' => 'Hola']]));
    (new RunConversationAgent($this->ws->id, $other->id, $asked->id))->failed(null);
    expect($other->fresh()->ai_hold)->toBeNull();
});

it('esperar a que termine otra respuesta del mismo chat no gasta los intentos ni ocupa el proceso', function () {
    Queue::fake();
    $inbound = recoveryInbound($this, $this->chat);
    $lock = Cache::lock('igr-agent:conversation:'.$this->chat->id, 170);
    $lock->get();
    $this->travelTo(now());
    Sleep::fake(syncWithCarbon: true);
    recoveryRun($this, $this->chat, $inbound);
    Queue::assertPushed(RunConversationAgent::class, fn (RunConversationAgent $job) => $job->messageId === $inbound->id && $job->delay === 3);
    // Eran hasta 30 s con el proceso tomado (0.84.0): con uno o dos, los demás clientes esperaban.
    Sleep::assertNeverSlept();

    // El que esperaba la hora de cierre la sigue esperando.
    $closing = new RunConversationAgent($this->ws->id, $this->chat->id, $inbound->id, 2);
    $closing->atClosing = true;
    ($this->in)(fn () => $closing->handle(app(ConversationAgent::class)));
    Queue::assertPushed(RunConversationAgent::class, fn (RunConversationAgent $job) => $job->atClosing && $job->waited === 2);
    $lock->release();
});

it('al terminar suelta el candado del chat, también si la IA falla', function () {
    Queue::fake();
    $agent = Mockery::mock(ConversationAgent::class);
    $agent->shouldReceive('onInbound')->once()->andThrow(new RuntimeException('se cayó'));
    $job = new RunConversationAgent($this->ws->id, $this->chat->id, recoveryInbound($this, $this->chat)->id);
    expect(fn () => ($this->in)(fn () => $job->handle($agent)))->toThrow(RuntimeException::class);
    expect(Cache::lock('igr-agent:conversation:'.$this->chat->id, 5)->get())->toBeTrue();
});

it('un seguimiento no espera a un chat que está respondiendo', function () {
    Queue::fake();
    $this->travelTo(now());
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::lock('igr-agent:conversation:'.$this->chat->id, 170);
    $lock->get();
    ($this->in)(fn () => app()->call([new SendAgentFollowUp($this->ws->id, $this->chat->id), 'handle']));
    Sleep::assertNeverSlept();
    $lock->release();
});

it('el aviso de «sin respuesta» se cuenta desde que le toca a la IA', function () {
    Queue::fake();
    config(['igr-ai.agent.no_reply_notice_seconds' => 90]);
    WatchUnansweredChat::schedule($this->chat, recoveryInbound($this, $this->chat), 300);
    Queue::assertPushed(WatchUnansweredChat::class, fn (WatchUnansweredChat $job) => $job->delay === 390);
});

it('una caída de la IA avisa una vez, sin apagarla en el chat, y el cliente recibe un solo «en un momento te respondemos»', function () {
    Queue::fake();
    config(['queue.default' => 'redis']);
    FakeAiGateway::install()->failWith('provider')->failWith('provider');
    recoveryRun($this, $this->chat, recoveryInbound($this, $this->chat));

    $chat = $this->chat->fresh();
    expect($chat->ai_mode)->toBe('auto')->and($chat->ai_hold)->toBe('handoff')->and($chat->handoff_reason)->toBe(SalesAgent::UNAVAILABLE)
        ->and(recoveryTexts($this))->toBe(['Recibimos tu mensaje. En un momento te respondemos.']);
    Queue::assertPushedTimes(RecoverAiChats::class, 1);

    recoveryRun($this, $this->chat, recoveryInbound($this, $this->chat, '¿Hola?'));
    expect($this->dispatcher->dispatched)->toHaveCount(1)
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'handoff')->count()))->toBe(1)
        ->and(($this->in)(fn () => AgentTurn::query()->orderByDesc('id')->first()->status))->toBe('failed');
    Queue::assertPushedTimes(RecoverAiChats::class, 1);
});

it('sin cupo, el cliente queda en manos de una persona y la IA tampoco se apaga en el chat', function () {
    FakeAiGateway::install()->failWith('budget');
    recoveryRun($this, $this->chat, recoveryInbound($this, $this->chat));
    expect(recoveryTexts($this)[0])->toStartWith('Te comunico con una persona')->and($this->chat->fresh()->ai_mode)->toBe('auto');
});

it('cuando la IA vuelve prueba con un chat y después responde los demás que nadie tomó', function () {
    FakeAiGateway::install()->failWith('provider')->failWith('provider')->failWith('provider')->failWith('provider');
    $luis = recoveryChat($this, 'Luis');
    $taken = recoveryChat($this, 'Eva');
    $old = recoveryChat($this, 'Leo');
    foreach ([$old, $this->chat, $luis, $taken] as $chat) {
        recoveryRun($this, $chat, recoveryInbound($this, $chat));
    }
    ($this->in)(fn () => app(UpdateConversation::class)->take($taken->fresh(), $this->owner->id));
    ($this->in)(fn () => Message::query()->where('conversation_id', $old->id)->update(['created_at' => now()->subHours(3)]));

    Queue::fake();
    $tick = fn () => ($this->in)(fn () => (new RecoverAiChats($this->ws->id))->withFakeQueueInteractions()->handle(app(AiAvailability::class)));
    $tick();
    Queue::assertPushedTimes(RunConversationAgent::class, 1);
    $canary = Queue::pushed(RunConversationAgent::class)->first();

    // Volvió: el que se probó sale y deja de esperar a una persona.
    FakeAiGateway::install()->reply('Sí, enviamos a Pereira.');
    ($this->in)(fn () => $canary->handle(app(ConversationAgent::class)));
    $first = ($this->in)(fn () => Conversation::query()->findOrFail($canary->conversationId));
    expect($first->ai_hold)->toBeNull()->and($first->handoff_reason)->toBeNull()->and($first->ai_mode)->toBe('auto')->and($first->awaiting_since)->toBeNull();

    $rest = recoveryChat($this, 'Sol');
    FakeAiGateway::install()->failWith('provider');
    recoveryRun($this, $rest, recoveryInbound($this, $rest));
    FakeAiGateway::install()->reply('Listo.');
    recoveryRun($this, $first, recoveryInbound($this, $first, 'Gracias'));

    Queue::fake();
    $tick();
    $left = array_values(array_diff([$this->chat->id, $luis->id], [$first->id]));
    expect(Queue::pushed(RunConversationAgent::class)->pluck('conversationId')->sort()->values()->all())->toBe(collect([...$left, $rest->id])->sort()->values()->all());
});

it('sin cupo o apagada no prueba, y sin chats por responder deja de mirar', function () {
    FakeAiGateway::install()->failWith('provider');
    recoveryRun($this, $this->chat, recoveryInbound($this, $this->chat));
    $ai = FakeAiGateway::install();
    $ai->enabled = false;
    Queue::fake();
    $look = function (): RecoverAiChats {
        $job = (new RecoverAiChats($this->ws->id))->withFakeQueueInteractions();
        ($this->in)(fn () => $job->handle(app(AiAvailability::class)));

        return $job;
    };
    $look()->assertReleased(60);
    Queue::assertNotPushed(RunConversationAgent::class);

    ($this->in)(fn () => app(UpdateConversation::class)->status($this->chat->fresh(), 'closed', $this->owner->id));
    $look()->assertNotReleased();
});

it('devuelve varios chats a la IA a la vez, solo los que la persona ve', function () {
    Queue::fake();
    $luis = recoveryChat($this, 'Luis', ['ai_mode' => 'off', 'ai_hold' => 'handoff', 'handoff_reason' => 'needs_person']);
    $team = recoveryChat($this, 'Eva', ['ai_mode' => 'off', 'ai_hold' => 'team']);
    $review = recoveryChat($this, 'Sol', ['ai_hold' => 'review']);
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $foreign = app(CurrentWorkspace::class)->run($other, fn () => Conversation::query()->create(['workspace_id' => $other->id, 'status' => 'open', 'ai_mode' => 'off', 'ai_hold' => 'handoff', 'channel_account_id' => $this->account->id,
        'contact_id' => Contact::query()->create(['workspace_id' => $other->id, 'first_name' => 'Ajena'])->id]));
    recoveryInbound($this, $luis);
    $ids = array_map(fn (Conversation $c) => $c->publicId(), [$luis, $team, $review, $this->chat, $foreign]);

    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/give-back", ['conversations' => $ids])->assertOk()->assertExactJson(['returned' => 2, 'skipped' => 3]);
    expect($luis->fresh()->ai_mode)->toBe('auto')->and($luis->fresh()->ai_hold)->toBeNull()->and($team->fresh()->ai_mode)->toBe('auto')
        ->and($review->fresh()->ai_hold)->toBe('review')
        ->and(app(CurrentWorkspace::class)->run($other, fn () => $foreign->fresh()->ai_mode))->toBe('off');
    Queue::assertPushed(RunConversationAgent::class, fn (RunConversationAgent $job) => $job->conversationId === $luis->id);

    // Quien solo ve sus chats no toca los de los demás.
    ($this->in)(fn () => $luis->fresh()->forceFill(['ai_mode' => 'off', 'ai_hold' => 'handoff'])->save());
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->postJson("{$this->api}/conversations/give-back", ['conversations' => [$luis->publicId()]])->assertOk()->assertExactJson(['returned' => 0, 'skipped' => 1]);
    expect($luis->fresh()->ai_mode)->toBe('off');
});
