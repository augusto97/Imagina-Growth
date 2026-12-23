<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Support\TeamStepsIn;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Si alguien del equipo se encarga del chat mientras la IA prepara su respuesta (0.84.0, auditoría C1), la de la IA no sale: antes
 * el cliente recibía las dos, o un «Te comunico con una persona» después de que esa persona ya le había respondido.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura', 'country' => 'CO',
        'phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+573001234567')]));
    $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id,
        'status' => 'open', 'opened_at' => now()->subMinutes(5), 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now(), 'awaiting_since' => now(), 'unread_count' => 1]));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Hacemos páginas web.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'learning' => ['mode' => 'off', 'memory' => false]]));
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    $n = 0;
    Http::fake(['graph.test/*' => function () use (&$n) {
        $n++;

        return Http::response(['messages' => [['id' => 'wamid.OUT'.$n]]]);
    }]);
    $this->chat = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->conversation->publicId()}";
    $this->inbound = stepInbound($this, '¿Cuánto vale la página informativa?');
    // Lo que puede hacer la persona mientras tanto.
    $this->does = [
        'escribe' => fn () => $this->actingAs($this->owner)->postJson($this->chat.'/messages', ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => 'Hola Laura, soy Marta, ya te ayudo'])->assertCreated(),
        'apaga la IA' => fn () => $this->actingAs($this->owner)->patchJson($this->chat, ['ai_mode' => 'off'])->assertOk(),
        'cierra el chat' => fn () => $this->actingAs($this->owner)->patchJson($this->chat, ['status' => 'closed'])->assertOk(),
        'lo toma' => fn () => ($this->in)(fn () => app(UpdateConversation::class)->take($this->conversation->fresh(), $this->owner->id)),
        'bloquea a la persona' => fn () => ($this->in)(fn () => $this->conversation->fresh()->forceFill(['blocked_at' => now(), 'blocked_scope' => 'here'])->save()),
    ];
});

function stepInbound($test, string $text): Message
{
    return ($test->in)(function () use ($test, $text) {
        $m = new Message;
        $m->forceFill([
            'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->account->id, 'conversation_id' => $test->conversation->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service',
            'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => $text], 'created_at' => now()->subMinute(),
        ])->save();

        return $m;
    });
}

function stepRun($test, ?Message $inbound = null): AgentTurn
{
    $inbound ??= $test->inbound;
    ($test->in)(fn () => (new RunConversationAgent($test->ws->id, $test->conversation->id, $inbound->id))->handle(app(ConversationAgent::class)));

    return ($test->in)(fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->latest('id')->firstOrFail());
}

/** @return list<string> lo que le llegó al cliente */
function stepTold(): array
{
    return Http::recorded(fn ($r) => isset($r['text']['body']))->map(fn ($pair) => (string) $pair[0]['text']['body'])->values()->all();
}

it('la respuesta de la IA no sale si alguien del equipo se encargó mientras la preparaba', function (string $what) {
    FakeAiGateway::install()->during(fn () => $this->does[$what]())->reply('¡Hola! Con gusto te cuento de la página informativa. ¿Qué necesitas que tenga?');
    $turn = stepRun($this);
    expect(stepTold())->toBe($what === 'escribe' ? ['Hola Laura, soy Marta, ya te ayudo'] : [])
        ->and($turn->status)->toBe('superseded')->and($turn->handoff_reason)->toBe(TeamStepsIn::REASON)->and($turn->reply_message_id)->toBeNull();
    $chat = $this->conversation->fresh();
    expect($chat->ai_hold)->not->toBe('handoff')->and($what === 'cierra el chat' ? $chat->status : 'closed')->toBe('closed');
})->with(['escribe', 'apaga la IA', 'cierra el chat', 'lo toma', 'bloquea a la persona']);

it('tampoco pasa el chat ni se despide si la persona ya respondió', function (Closure $script) {
    $script(FakeAiGateway::install()->during($this->does['escribe']));
    $turn = stepRun($this);
    expect(stepTold())->toBe(['Hola Laura, soy Marta, ya te ayudo'])->and($turn->status)->toBe('superseded');
    $chat = $this->conversation->fresh();
    expect($chat->ai_hold)->toBe('team')->and($chat->handoff_reason)->toBeNull()->and($chat->awaiting_since)->toBeNull()
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'handoff')->count()))->toBe(0);
})->with([
    'pidió pasarlo' => [fn ($ai) => $ai->callTool('handoff_to_human', ['reason' => 'asks_human', 'summary' => 'Pide una persona'])->reply('Te comunico con una persona del equipo.')],
    'quedó vacía' => [fn ($ai) => $ai->reply('')->reply('')],
    'la IA no estaba' => [fn ($ai) => $ai->failWith('provider')],
]);

it('sin nadie de por medio la IA responde como siempre, una sola vez', function () {
    FakeAiGateway::install()->reply('¡Hola! Con gusto te cuento de la página informativa. ¿Qué necesitas que tenga?');
    expect(stepRun($this)->status)->toBe('replied')->and(stepTold())->toHaveCount(1);
});

it('si la persona le devuelve el chat a la IA con el mensaje sin responder, la IA lo contesta', function () {
    FakeAiGateway::install()->during($this->does['apaga la IA'])->reply('Primera')->reply('¡Hola! Ya te cuento de la página informativa.');
    stepRun($this);
    ($this->in)(fn () => app(UpdateConversation::class)->aiMode($this->conversation->fresh(), 'auto', $this->owner->id));
    expect(stepRun($this)->status)->toBe('replied')->and(stepTold())->toBe(['¡Hola! Ya te cuento de la página informativa.']);
});

it('lo que la IA ya dejó en la fila tampoco sale si el equipo se encargó antes', function (string $what) {
    Queue::fake([SendMessageJob::class]);
    FakeAiGateway::install()->reply('¡Hola! Con gusto te cuento de la página informativa. ¿Qué necesitas que tenga?');
    expect(stepRun($this)->status)->toBe('replied');
    $ofAi = ($this->in)(fn () => Message::query()->where('idempotency_key', 'like', 'agent:%')->sole());
    $this->travel(2)->seconds();
    $this->does[$what]();
    ($this->in)(fn () => app()->call([new SendMessageJob($this->ws->id, $ofAi->id), 'handle']));
    expect(stepTold())->toBe([])->and($ofAi->refresh()->status)->toBe('denied')->and($ofAi->failed_reason)->toBe('Alguien del equipo se encargó del chat antes');
})->with(['escribe', 'apaga la IA', 'cierra el chat', 'lo toma']);

it('lo que la IA dejó en la fila sí sale si nadie se metió, aunque ella misma pase o cierre el chat', function (Closure $after) {
    Queue::fake([SendMessageJob::class]);
    FakeAiGateway::install()->reply('¡Hola! Con gusto te cuento de la página informativa. ¿Qué necesitas que tenga?');
    stepRun($this);
    $this->travel(2)->seconds();
    ($this->in)(fn () => $after($this->conversation->fresh()));
    ($this->in)(fn () => Message::query()->where('idempotency_key', 'like', 'agent:%')->get()->each(fn (Message $m) => app()->call([new SendMessageJob($this->ws->id, $m->id), 'handle'])));
    expect(stepTold())->toHaveCount(1);
})->with([
    'nada' => [fn () => null],
    'lo cierra la IA' => [fn ($chat) => app(UpdateConversation::class)->status($chat, 'closed', 'ai')],
    'lo pasa la IA' => [fn ($chat) => app(UpdateConversation::class)->handoff($chat, 'needs_person', 'ai')],
]);
