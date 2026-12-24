<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\SendAutoReply;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Jobs\WatchUnansweredChat;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Support\TeamStepsIn;
use App\Domain\Inbox\Tasks\AdvanceChatTask;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;

/*
 * «Deshacer un envío» (0.88.0, `HeldSends`) y todo lo que contesta o avisa solo: mientras una persona todavía puede deshacer lo que
 * escribió, la IA, las acciones del chat, la bienvenida y los avisos de demora esperan. Si sale, contestó ella; si lo deshace, siguen.
 */
require_once __DIR__.'/../Inbox/ChatTaskFixtures.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    Str::createUlidsUsing(fn () => new Ulid(Ulid::generate(CarbonImmutable::now())));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura', 'country' => 'CO',
        'phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+573001234567')]));
    $this->chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id,
        'status' => 'open', 'opened_at' => now()->subMinutes(5), 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now(), 'awaiting_since' => now(), 'unread_count' => 1]));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Hacemos páginas web.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'learning' => ['mode' => 'off', 'memory' => false]]));
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    Http::fake(['graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
    $this->url = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}";
    $this->ask = ($this->in)(function () {
        $m = new Message;
        $m->forceFill([
            'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id, 'conversation_id' => $this->chat->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.IN1', 'direction' => 'in', 'kind' => 'service',
            'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => '¿Cuánto vale la página informativa?'], 'created_at' => now(),
        ])->save();

        return $m;
    });
    $this->travel(30)->seconds();
    $this->client = (string) Str::uuid();
    $this->hold = fn (array $more = []) => $this->actingAs($this->owner)->postJson("{$this->url}/held", ['client_id' => $this->client, 'seconds' => 5,
        'items' => [['type' => 'text', 'client_id' => $this->client, 'text' => 'Hola Laura, soy Marta, ya te ayudo']], ...$more])->assertCreated();
    $this->release = fn () => $this->actingAs($this->owner)->postJson("{$this->url}/held/{$this->client}/release")->assertOk()->assertJsonPath('data.status', 'sent');
    $this->undo = fn () => $this->actingAs($this->owner)->postJson("{$this->url}/held/{$this->client}/undo")->assertOk()->assertJsonPath('data.status', 'undone');
    $this->agent = fn (?RunConversationAgent $job = null) => ($this->in)(fn () => ($job ?? new RunConversationAgent($this->ws->id, $this->chat->id, $this->ask->id))->handle(app(ConversationAgent::class)));
    $this->told = fn (): array => Http::recorded(fn ($r) => isset($r['text']['body']))->map(fn ($pair) => (string) $pair[0]['text']['body'])->values()->all();
    $this->reply = '¡Hola! Con gusto te cuento de la página informativa. ¿Qué necesitas que tenga?';
});

afterEach(fn () => Str::createUlidsNormally());

it('la IA no contesta mientras una persona puede deshacer lo suyo: si sale, contestó ella', function () {
    $ai = FakeAiGateway::install()->reply($this->reply);
    Queue::fake([RunConversationAgent::class]);
    ($this->hold)();
    ($this->agent)();
    $next = null;
    Queue::assertPushed(RunConversationAgent::class, function (RunConversationAgent $job) use (&$next): bool {
        $next = $job;

        return $job->held === 1 && $job->delay === HeldSends::LOOK_SECONDS && $job->messageId === $this->ask->id;
    });
    $this->travel(5)->seconds();
    ($this->release)();
    ($this->agent)($next);

    expect(($this->told)())->toBe(['Hola Laura, soy Marta, ya te ayudo'])
        ->and($ai->requests)->toBe([])
        ->and($this->chat->fresh()->ai_hold)->toBe('team')
        // La pausa del equipo cuenta desde que escribió.
        ->and($this->chat->fresh()->ai_mode)->toBe('off');
    Queue::assertPushed(RunConversationAgent::class, 1);
});

it('si lo deshace, le toca a la IA', function () {
    FakeAiGateway::install()->reply($this->reply);
    Queue::fake([RunConversationAgent::class]);
    ($this->hold)();
    ($this->agent)();
    ($this->undo)();
    ($this->agent)();

    expect(($this->told)())->toBe([$this->reply]);
});

it('si la IA ya estaba preparando la suya, no sale; y si la persona lo deshace, la vuelve a preparar', function () {
    FakeAiGateway::install()->during($this->hold)->reply('Primera')->reply($this->reply);
    Queue::fake([RunConversationAgent::class]);
    ($this->agent)();
    $turn = ($this->in)(fn () => AgentTurn::query()->where('inbound_message_id', $this->ask->id)->sole());
    expect(($this->told)())->toBe([])->and($turn->status)->toBe('superseded')->and($turn->handoff_reason)->toBe(TeamStepsIn::REASON);
    Queue::assertNothingPushed();

    ($this->undo)();
    $again = null;
    Queue::assertPushed(RunConversationAgent::class, function (RunConversationAgent $job) use (&$again): bool {
        $again = $job;

        return $job->messageId === $this->ask->id;
    });
    ($this->agent)($again);
    expect(($this->told)())->toBe([$this->reply]);
});

it('lo que la IA ya había dejado en la fila espera: sobra si la persona contesta y sale si lo deshace', function (bool $undoes) {
    Queue::fake([SendMessageJob::class]);
    FakeAiGateway::install()->reply($this->reply);
    ($this->agent)();
    $ofAi = ($this->in)(fn () => Message::query()->where('idempotency_key', 'like', 'agent:%')->sole());
    $this->travel(1)->seconds();
    ($this->hold)();
    $send = fn () => ($this->in)(fn () => app()->call([new SendMessageJob($this->ws->id, $ofAi->id), 'handle']));
    $send();
    expect(($this->told)())->toBe([])->and($ofAi->refresh()->status)->toBe('queued');

    $undoes ? ($this->undo)() : ($this->release)();
    $send();
    expect($ofAi->refresh()->status)->toBe($undoes ? 'sent' : 'denied')
        ->and(($this->told)())->toBe($undoes ? [$this->reply] : []);
})->with(['lo deshace' => true, 'sale' => false]);

it('«Que siga la IA» se respeta: la persona contesta y la IA sigue atendiendo', function () {
    ($this->hold)(['keep_ai' => true]);
    ($this->release)();
    expect($this->chat->fresh()->ai_mode)->toBe('auto')->and($this->chat->fresh()->ai_hold)->toBeNull();
});

it('si nadie lo suelta ni lo deshace, la IA no se queda mirando para siempre', function () {
    FakeAiGateway::install();
    ($this->hold)();
    ($this->agent)(); // la cola de las pruebas corre todas las vueltas seguidas
    expect(($this->told)())->toBe([]);
});

it('los que vigilan la demora no avisan de un chat que ya se está contestando', function () {
    ($this->in)(fn () => $this->ws->forceFill(['settings' => ['inbox' => ['service' => ['response' => ['enabled' => true, 'minutes' => 1, 'count' => 'always', 'reassign' => false]]]] + (array) $this->ws->settings])->save());
    $late = new WatchResponseTime($this->ws->id, $this->chat->id, $this->chat->fresh()->awaiting_since->getTimestamp());
    $unanswered = new WatchUnansweredChat($this->ws->id, $this->chat->id, $this->ask->id);
    $this->travel(40)->seconds();
    ($this->hold)();
    Queue::fake([WatchResponseTime::class, WatchUnansweredChat::class]);
    ($this->in)(fn () => app()->call([$late, 'handle']));
    ($this->in)(fn () => app()->call([$unanswered, 'handle']));
    expect($this->chat->fresh()->response_late_at)->toBeNull()
        ->and(DB::table('notices')->whereIn('kind', ['conversation.response_late', 'conversation.no_reply'])->count())->toBe(0);
    Queue::assertPushed(WatchResponseTime::class, fn (WatchResponseTime $job): bool => $job->held === 1 && $job->delay === HeldSends::LOOK_SECONDS);

    // Lo deshizo: sigue sin respuesta y sí queda tarde.
    ($this->undo)();
    ($this->in)(fn () => app()->call([$late, 'handle']));
    expect($this->chat->fresh()->response_late_at)->not->toBeNull();
});

it('ni la bienvenida ni una acción del chat se meten en esos segundos', function () {
    ($this->hold)();
    Queue::fake([AdvanceChatTask::class]);
    $task = chatTaskRunning($this->ws, $this->chat);
    ($this->in)(fn () => (new SendAutoReply($this->ws->id, $this->chat->id, $this->ask->id, 'welcome'))->handle(app(MessageDispatcher::class)));
    ($this->in)(fn () => app()->call([new AdvanceChatTask($this->ws->id, $this->chat->id, $this->ask->id), 'handle']));

    expect(($this->told)())->toBe([])
        ->and(($this->in)(fn () => ChatTask::query()->findOrFail($task->id)->status))->toBe('running');
    Queue::assertPushed(AdvanceChatTask::class, fn (AdvanceChatTask $job): bool => $job->held === 1 && $job->delay === HeldSends::LOOK_SECONDS);
});
