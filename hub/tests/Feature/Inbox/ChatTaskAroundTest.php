<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Engine\Handlers\ChatReplyHandler;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Inbox\Tasks\AdvanceChatTask;
use App\Domain\Inbox\Tasks\ChatTasks;
use App\Domain\Inbox\Tasks\EndChatTask;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRules;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/ChatActionsFixtures.php';

/*
 * Lo que pasa alrededor de una acción del chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §7.3 y §8.7): se detiene cuando
 * alguien del equipo atiende, y mientras corre nadie más le contesta a la persona.
 */
uses(MessagingFixtures::class);

/** El agente de prueba: anota a qué le habría respondido. */
final class ChatTaskAgentDouble implements ConversationAgent
{
    /** @var list<string> */
    public array $handled = [];

    public function onInbound(Conversation $conversation, Message $inbound): void
    {
        $this->handled[] = $conversation->ai_mode.':'.(((array) $inbound->payload)['text'] ?? '');
    }

    public function suggest(Conversation $conversation, ?Message $message = null): ?string
    {
        return null;
    }
}

beforeEach(function () {
    $this->setUpMessaging();
    cbrSetUp($this);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->ai = FakeAiGateway::install();
    ($this->in)(fn () => $this->chat->forceFill(['opened_at' => now()])->save());
    $this->base = "/api/w/{$this->ws->publicId()}/inbox";
    $this->url = "{$this->base}/conversations/{$this->chat->publicId()}";
    $this->start = fn (string $after = 'team') => ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => $after]);
});

it('se detiene una sola vez cuando alguien del equipo atiende, y la IA queda como si hubiera escrito', function (string $how, string $reason) {
    $other = $this->addMember($this->ws, WorkspaceRole::Admin);
    ($this->start)();
    $this->travel(5)->seconds();
    $chat = fn (): Conversation => $this->chat->fresh();
    $update = fn (): UpdateConversation => app(UpdateConversation::class);
    ($this->in)(fn () => match ($how) {
        'escribe' => app(SendInboxMessage::class)->handle($chat(), ['type' => 'text', 'text' => 'Te ayudo yo'], $other->id),
        'escribe sin quitarle el chat a la IA' => app(SendInboxMessage::class)->handle($chat(), ['type' => 'text', 'text' => 'Te ayudo yo', 'keep_ai' => true], $other->id),
        'escribe desde el celular' => $update()->pauseForTeam($chat(), 'business_app', at: CarbonImmutable::now()),
        'contesta una llamada' => $update()->pauseForTeam($chat(), $other->id, true),
        'toma el chat' => $update()->take($chat(), $other->id),
        'lo cierra' => $update()->status($chat(), 'closed', $other->id),
        'le devuelve el chat a la IA' => $update()->aiMode($chat(), 'auto', $other->id),
    });
    expect(ctaTask($this))->status->toBe('stopped')->end_reason->toBe($reason)->active_conversation_id->toBeNull()
        ->and(ctaEvents($this))->toHaveCount(2)
        // Quien la detuvo ya sabe: no se le avisa a nadie.
        ->and(ctaNotices($this))->toBe([]);
    $chat = $chat();
    if ($how === 'le devuelve el chat a la IA') {
        expect($chat)->ai_mode->toBe('auto')->ai_hold->toBeNull(); // igual que los ajustes: vuelve a seguirlos
    } else {
        expect($chat)->ai_mode->toBe('off')->ai_hold->toBe('team')->ai_resume_at->not->toBeNull();
    }
    // Lo que escriba después ya no es para la acción.
    $sent = count(ctaSent($this));
    ctaSays($this, 'el viernes en la tarde');
    expect(ctaTask($this)->prompts)->toBe(1)->and(ctaEvents($this))->toHaveCount(2);
    // Con el chat de vuelta en la IA, o en un chat cerrado que vuelve a abrirse, ya responde el agente.
    if (! in_array($how, ['le devuelve el chat a la IA', 'lo cierra'], true)) {
        expect(ctaSent($this))->toHaveCount($sent);
    }
})->with([
    ['escribe', 'team_wrote'], ['escribe sin quitarle el chat a la IA', 'team_wrote'], ['escribe desde el celular', 'team_wrote'], ['contesta una llamada', 'taken'],
    ['toma el chat', 'taken'], ['lo cierra', 'chat_closed'], ['le devuelve el chat a la IA', 'team_stopped'],
]);

it('un mensaje del celular de antes de la acción que llega tarde no la detiene', function () {
    ($this->start)();
    ($this->in)(fn () => app(UpdateConversation::class)->pauseForTeam($this->chat->fresh(), 'business_app', at: CarbonImmutable::now()->subMinutes(3)));
    expect(ctaTask($this)->status)->toBe('running')->and($this->chat->fresh()->ai_hold)->toBe('task');
});

it('mientras corre, nadie más le contesta: ni el agente, ni la bienvenida, ni un flujo, y el equipo no recibe un aviso por cada respuesta', function () {
    $agent = new ChatTaskAgentDouble;
    app()->instance(ConversationAgent::class, $agent);
    $push = FakePushNotifier::install();
    $settings = (array) ($this->ws->fresh()->settings ?? []);
    $settings['inbox'] = ['auto_reply' => ['welcome' => ['enabled' => true, 'text' => 'Bienvenida'], 'away' => ['enabled' => true, 'text' => 'Fuera de horario'], 'reply_minutes' => 30]];
    $this->ws->forceFill(['settings' => $settings])->save();
    ($this->start)();
    $push->sent = [];
    Queue::fake([WatchResponseTime::class]);
    ctaSays($this, 'El viernes en la tarde');

    expect(ctaSent($this))->toHaveCount(2)->and(ctaSent($this)[1])->toContain('viernes 8')
        ->and(collect($agent->handled)->reject(fn (string $h) => str_starts_with($h, 'off:'))->all())->toBe([])
        ->and($push->sent)->toBe([]);
    Queue::assertNotPushed(WatchResponseTime::class);
    ($this->in)(function () {
        expect(AgentTurn::query()->count())->toBe(0);
        $state = new RunState($this->ws, new Flow, (new FlowRun)->forceFill(['contact_id' => $this->contact->id, 'is_holdout' => false, 'is_test' => false]), Graph::fromArray(['nodes' => [], 'edges' => []]), $this->contact, 1, null, CarbonImmutable::now());
        $outcome = app(ChatReplyHandler::class)->handle($state, ['id' => 'n1', 'type' => 'chat_reply', 'config' => ['text' => 'Gracias por escribir']]);
        expect(json_encode($outcome))->toContain('chat_busy');
    });
    expect(ctaSent($this))->toHaveCount(2);
});

it('el agente no retoma ni recuerda un chat con una acción en curso o con una hora apartada', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['follow_up' => json_encode([...FollowUpRules::starter(), 'best_hour' => false])]));
    Cache::flush();
    $plan = fn (): string => json_encode(($this->in)(fn () => FollowUpPlan::for($this->ws, $this->chat->fresh(), AgentFollowUp::rules(AgentConfig::published($this->ws->id), $this->chat->fresh()))));
    ($this->start)();
    expect($plan())->toContain('"task"');
    $this->travel(100)->minutes();
    $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    expect(ctaSent($this))->toHaveCount(1);
    ($this->in)(fn () => app(EndChatTask::class)->inChat($this->chat->fresh(), 'team_stopped', $this->owner->id));
    cbrHold($this);
    expect($plan())->toContain('"held"');
});

it('el cierre por inactividad la deja en paz', function () {
    $settings = (array) ($this->ws->fresh()->settings ?? []);
    $settings['inbox'] = ['service' => ServiceLevel::normalize(['idle' => ['enabled' => true, 'remind' => true, 'remind_hours' => 1, 'close_hours' => 1]])];
    $this->ws->forceFill(['settings' => $settings])->save();
    ($this->start)();
    $this->travel(90)->minutes();
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    expect(ctaSent($this))->toHaveCount(1)->and($this->chat->fresh()->status)->toBe('open')->and(ctaTask($this)->status)->toBe('running');
});

it('si la persona no responde en 2 horas termina sin escribirle más, y si dura más de un día también', function () {
    ($this->start)();
    $this->travel(119)->minutes();
    $this->artisan('igr:inbox:tasks')->assertSuccessful();
    expect(ctaTask($this)->status)->toBe('running');
    $this->travel(1)->minutes();
    $this->artisan('igr:inbox:tasks')->assertSuccessful();
    $this->artisan('igr:inbox:tasks')->assertSuccessful();
    expect(ctaTask($this))->status->toBe('expired')->end_reason->toBe('no_answer')
        ->and(ctaSent($this))->toHaveCount(1)->and(ctaNotices($this))->toHaveCount(1)
        ->and($this->chat->fresh())->ai_hold->toBe('team');

    ($this->start)();
    // Responde cada tanto, así que el tope de 2 horas no la cierra: la cierra el de un día.
    foreach (range(1, 12) as $i) {
        $this->travel(118)->minutes();
        $task = ctaTask($this);
        if ($task->status !== 'running') {
            break;
        }
        ($this->in)(fn () => ChatTask::query()->whereKey($task->id)->update(['last_prompt_at' => now(), 'expires_at' => ChatTasks::expiresAt($task)]));
    }
    $this->travel(30)->minutes();
    $this->artisan('igr:inbox:tasks')->assertSuccessful();
    expect(ctaTask($this))->status->toBe('expired')->end_reason->toBe('too_long');
});

it('si la respuesta quedó sin leer, el cierre no la da por perdida: la atiende', function () {
    ($this->start)();
    Queue::fake([AdvanceChatTask::class]);
    ctaSays($this, 'El viernes en la tarde'); // el trabajo se perdió
    Queue::assertPushed(AdvanceChatTask::class, 1);
    $this->travel(2)->hours();
    $this->artisan('igr:inbox:tasks')->assertSuccessful();
    Queue::assertPushed(AdvanceChatTask::class, 2);
    expect(ctaTask($this)->status)->toBe('running');
});

it('si pide no recibir más mensajes, termina y no se le escribe más de la acción', function () {
    ($this->start)();
    ctaSays($this, 'STOP');
    expect(ctaTask($this))->status->toBe('stopped')->end_reason->toBe('opt_out');
    $sent = ctaSent($this);
    foreach (array_slice($sent, 1) as $text) {
        expect($text)->not->toContain('Cuando quieras seguir')->not->toContain('Te paso con');
    }
    ctaSays($this, 'el viernes en la tarde');
    expect(ctaTask($this)->prompts)->toBe(1);
});

it('una queja que pasa el chat a una persona termina la acción con un solo aviso', function () {
    ($this->start)();
    ($this->in)(fn () => app(UpdateConversation::class)->handoff($this->chat->fresh(), 'complaint', 'ai'));
    expect(ctaTask($this)->status)->toBe('stopped')->and($this->chat->fresh()->ai_hold)->toBe('handoff')
        ->and(array_column(ctaNotices($this), 'kind'))->not->toContain('conversation.task_ended');
});

it('una acción que ya no corre no deja el chat en pausa para siempre', function () {
    ($this->start)();
    // Se perdió el final (un corte a mitad de camino): el chat quedó marcado y la acción no.
    DB::table('chat_tasks')->where('conversation_id', $this->chat->id)->update(['status' => 'expired', 'active_conversation_id' => null, 'ended_at' => now()]);
    ($this->in)(fn () => AgentAttention::refresh($chat = $this->chat->fresh(), $this->contact, AgentSettings::current($this->ws->id), false) && $chat->save());
    expect($this->chat->fresh())->ai_hold->toBeNull()->ai_mode->toBe('auto');
});

it('al unir dos chats de la misma persona termina la del que desaparece y sigue la del otro', function () {
    $other = ($this->in)(function () {
        $loser = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'country' => 'CO']);

        return Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $loser->id, 'channel_account_id' => $this->wa->id, 'status' => 'open', 'ai_mode' => 'off', 'ai_hold' => 'task',
            'opened_at' => now(), 'last_inbound_at' => now()->subHour(), 'last_message_at' => now()->subHour(), 'window_expires_at' => now()->addHours(5)]);
    });
    $dropped = chatTaskRunning($this->ws, $other, ['started_by' => $this->owner->id]);
    ($this->start)();
    ($this->in)(fn () => app(MergeContacts::class)->handle($this->contact->fresh(), Contact::query()->findOrFail($other->contact_id), 'manual', $this->owner->id));
    ($this->in)(function () use ($dropped) {
        expect(Conversation::query()->where('contact_id', $this->contact->id)->count())->toBe(1);
        expect(ChatTask::query()->findOrFail($dropped->id))->status->toBe('stopped')->end_reason->toBe('merged');
        expect(ChatTask::query()->where('status', 'running')->pluck('conversation_id')->all())->toBe([$this->chat->id]);
    });
    expect($this->chat->fresh()->ai_hold)->toBe('task');
});

it('lo que no es para la acción sigue su camino: una foto, un mensaje de otro chat o el botón de otra cosa', function () {
    $second = ctaChat($this, 'web', 'web');
    ($this->start)();
    ctaSays($this, 'el viernes en la tarde', $second);
    expect(ctaTask($this)->prompts)->toBe(1)->and(ctaTask($this)->last_inbound_id)->toBeNull();
    ($this->in)(fn () => expect(Appointment::query()->count())->toBe(0));
});
