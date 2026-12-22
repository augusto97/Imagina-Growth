<?php

use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Holidays\Holidays;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Cuándo y a quién atiende el agente con IA (0.8.0, inteligencia.md §6.7): al instante, si nadie del equipo responde en
 * unos minutos, o solo fuera del horario; a todos o solo a los contactos nuevos; la pausa cuando el equipo escribe y el
 * regreso de la IA; «Tomar el chat» y «Devolver a la IA»; varios mensajes seguidos con una sola respuesta. De punta a
 * punta desde el webhook de Meta, con un agente de prueba que «responde» como lo haría el de verdad.
 */
uses(MessagingFixtures::class);

/** El agente de prueba: anota a qué mensaje respondió y, si responde solo, deja su mensaje en el chat como la IA. */
final class AttentionAgentDouble implements ConversationAgent
{
    /** @var list<string> */
    public array $handled = [];

    public function onInbound(Conversation $conversation, Message $inbound): void
    {
        $this->handled[] = (string) (((array) $inbound->payload)['text'] ?? '');
        if ($conversation->ai_mode !== 'auto') {
            return;
        }
        $out = Message::query()->create(['workspace_id' => $conversation->workspace_id, 'contact_id' => $conversation->contact_id, 'conversation_id' => $conversation->id,
            'channel_account_id' => $conversation->channel_account_id, 'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox',
            'status' => 'sent', 'payload' => ['text' => 'Respuesta de la IA']]);
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', 'ai', ['message' => $out->publicId()]);
    }

    public function suggest(Conversation $conversation, ?Message $message = null): ?string
    {
        return null;
    }
}

beforeEach(function () {
    $this->setUpMessaging();
    // Miércoles 18 de noviembre de 2026, 10:00 a. m. en Bogotá: horario del equipo (lunes a viernes de 8:00 a 18:00).
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->agentDouble = new AttentionAgentDouble;
    app()->instance(ConversationAgent::class, $this->agentDouble);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
});

/** @param array<string, mixed> $attention */
function attentionSettings($test, array $attention = [], string $mode = 'auto'): void
{
    ($test->in)(fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $test->ws->id], ['enabled' => true, 'default_mode' => $mode, 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'attention' => array_replace(AgentSettings::defaultAttention(), $attention), 'discount_rules' => ['enabled' => false]]));
}

function attentionSays($test, string $text): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

function attentionChat($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->firstOrFail());
}

function attentionTeamReplies($test, string $text = 'Hola, te ayudo yo'): void
{
    $test->actingAs($test->owner)->postJson("{$test->api}/conversations/".attentionChat($test)->publicId().'/messages', ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => $text])->assertCreated();
}

/** @return list<RunConversationAgent> */
function attentionJobs(): array
{
    $jobs = [];
    Queue::assertPushed(RunConversationAgent::class, function (RunConversationAgent $job) use (&$jobs) {
        $jobs[] = $job;

        return true;
    });

    return $jobs;
}

it('siempre: responde al instante y, al prenderla, también atiende los chats que ya estaban abiertos', function () {
    attentionSays($this, 'Hola');
    expect(attentionChat($this)->ai_mode)->toBe('off')->and($this->agentDouble->handled)->toBe([]);

    attentionSettings($this, ['when' => 'always']);
    attentionSays($this, '¿Tienen la pintura azul?');
    expect(attentionChat($this)->ai_mode)->toBe('auto')->and($this->agentDouble->handled)->toBe(['¿Tienen la pintura azul?']);
});

it('si nadie del equipo responde en X minutos: la IA espera; si alguien responde, no se mete', function () {
    attentionSettings($this, ['when' => 'no_reply', 'wait_minutes' => 5]);
    Queue::fake([RunConversationAgent::class]);
    attentionSays($this, '¿Hacen envíos a Medellín?');
    [$job] = attentionJobs();
    expect($job->delay)->toBe(300);
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/".attentionChat($this)->publicId())->assertOk();
    expect($detail->json('ai_status.reply_at'))->toBe(now()->addMinutes(5)->toIso8601String());

    $this->travel(2)->minutes();
    attentionTeamReplies($this);
    $chat = attentionChat($this);
    expect($chat->ai_mode)->toBe('off')->and($chat->ai_hold)->toBe('team')->and($chat->ai_resume_at?->getTimestamp())->toBe(now()->addHours(12)->getTimestamp());
    $this->travel(3)->minutes();
    ($this->in)(fn () => app()->call([$job, 'handle']));
    expect($this->agentDouble->handled)->toBe([]);
});

it('si nadie responde, la IA contesta a los minutos y desde ahí sigue al instante; fuera del horario, al instante', function () {
    attentionSettings($this, ['when' => 'no_reply', 'wait_minutes' => 10]);
    Queue::fake([RunConversationAgent::class]);
    attentionSays($this, 'Hola');
    attentionSays($this, '¿Cuánto vale el galón?');
    $jobs = attentionJobs();
    // El segundo mensaje no corre el plazo: se cuenta desde el primero sin responder.
    expect($jobs)->toHaveCount(2)->and($jobs[0]->delay)->toBe(600)->and($jobs[1]->delay)->toBe(600);
    $this->travel(10)->minutes();
    foreach ($jobs as $job) {
        ($this->in)(fn () => app()->call([$job, 'handle']));
    }
    // Un solo turno, para el último mensaje (lee los dos en el historial).
    expect($this->agentDouble->handled)->toBe(['¿Cuánto vale el galón?']);

    Queue::fake([RunConversationAgent::class]);
    attentionSays($this, '¿Y el de cuarto?');
    expect(attentionJobs()[0]->delay)->toBe(5);

    // Otro chat, a las 9 de la noche: fuera del horario responde al instante.
    ($this->in)(fn () => Conversation::query()->whereKey(attentionChat($this)->id)->update(['status' => 'closed']));
    $this->travelTo(CarbonImmutable::parse('2026-11-18 21:00:00', 'America/Bogota'));
    Queue::fake([RunConversationAgent::class]);
    attentionSays($this, 'Hola, ¿siguen abiertos?');
    expect(attentionJobs()[0]->delay)->toBe(5);
});

it('solo fuera del horario: en horario atiende el equipo y la IA no responde; de noche, sí', function () {
    attentionSettings($this, ['when' => 'out_of_hours']);
    Queue::fake([RunConversationAgent::class]);
    attentionSays($this, 'Hola');
    // En horario no responde: queda para la hora de cierre (0.78.0), por si nadie del equipo contesta.
    expect(attentionJobs())->toHaveCount(1)->and(attentionJobs()[0]->atClosing)->toBeTrue()
        ->and(CarbonImmutable::instance(attentionJobs()[0]->delay)->equalTo(CarbonImmutable::parse('2026-11-18 18:00:00', 'America/Bogota')))->toBeTrue();
    $chat = attentionChat($this);
    expect($chat->ai_mode)->toBe('auto')->and($chat->ai_hold)->toBeNull();
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$chat->publicId()}")->assertOk()->assertJsonPath('ai_status.team_hours', true);

    $this->travelTo(CarbonImmutable::parse('2026-11-18 19:30:00', 'America/Bogota'));
    attentionSays($this, '¿Mañana abren?');
    expect(attentionJobs()[1]->delay)->toBe(5)->and(attentionJobs()[1]->atClosing)->toBeFalse();
});

it('solo fuera del horario: al cerrar, la IA responde lo que el equipo dejó sin contestar y nada más (0.78.0)', function () {
    attentionSettings($this, ['when' => 'out_of_hours']);
    $this->travelTo(CarbonImmutable::parse('2026-11-18 17:55:00', 'America/Bogota'));
    Queue::fake([RunConversationAgent::class]);
    attentionSays($this, 'Hola');
    $this->travel(1)->minutes();
    attentionSays($this, '¿Tienen la talla M?');
    [$first, $second] = attentionJobs();

    // Antes del cierre todavía no le toca (el horario se alargó): vuelve a esperar.
    ($this->in)(fn () => $second->handle($this->agentDouble));
    expect($this->agentDouble->handled)->toBe([])->and(attentionJobs())->toHaveCount(3)->and(attentionJobs()[2]->waited)->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2026-11-18 18:00:01', 'America/Bogota'));
    ($this->in)(fn () => $first->handle($this->agentDouble));
    expect($this->agentDouble->handled)->toBe([]);
    ($this->in)(fn () => $second->handle($this->agentDouble));
    ($this->in)(fn () => attentionJobs()[2]->handle($this->agentDouble));
    expect($this->agentDouble->handled)->toBe(['¿Tienen la talla M?']);
});

it('solo fuera del horario: si el equipo respondió o cerró el chat, al cerrar la IA no escribe (0.78.0)', function (string $what) {
    attentionSettings($this, ['when' => 'out_of_hours']);
    Queue::fake([RunConversationAgent::class]);
    attentionSays($this, 'Hola');
    $what === 'reply' ? attentionTeamReplies($this)
        : $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/".attentionChat($this)->publicId(), ['status' => 'closed'])->assertOk();

    $this->travelTo(CarbonImmutable::parse('2026-11-18 18:00:01', 'America/Bogota'));
    ($this->in)(fn () => attentionJobs()[0]->handle($this->agentDouble));
    expect($this->agentDouble->handled)->toBe([]);
})->with(['reply', 'close']);

it('solo fuera del horario: un lunes festivo a las 10:00 la IA responde (todo el día es fuera de horario)', function () {
    attentionSettings($this, ['when' => 'out_of_hours']);
    // Lunes 16 de noviembre de 2026: Independencia de Cartagena, festivo en Colombia (se corre al lunes).
    $this->travelTo(CarbonImmutable::parse('2026-11-16 10:00:00', 'America/Bogota'));
    expect(Holidays::isHoliday('CO', now()->setTimezone('America/Bogota')))->toBeTrue();
    Queue::fake([RunConversationAgent::class]);
    attentionSays($this, 'Hola, ¿están atendiendo hoy?');
    expect(attentionJobs()[0]->delay)->toBe(5);
    $chat = attentionChat($this);
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$chat->publicId()}")->assertOk()->assertJsonPath('ai_status.team_hours', false);

    // Un lunes que no es festivo, a la misma hora, atiende el equipo.
    expect(($this->in)(fn () => AgentAttention::outOfHours($this->ws, AgentSettings::current($this->ws->id), CarbonImmutable::parse('2026-11-23 10:00:00', 'America/Bogota'))))->toBeFalse();
});

it('solo contactos nuevos: atiende el primer chat; a quien ya conversó o compró lo atiende el equipo', function () {
    attentionSettings($this, ['who' => 'new_contacts']);
    attentionSays($this, 'Hola, primera vez que escribo');
    expect(attentionChat($this)->ai_mode)->toBe('auto')->and($this->agentDouble->handled)->toHaveCount(1);

    // Se cierra y vuelve a escribir otro día: ya conversó antes.
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/".attentionChat($this)->publicId(), ['status' => 'closed'])->assertOk();
    $this->travel(2)->days();
    attentionSays($this, 'Hola de nuevo');
    expect(attentionChat($this)->ai_mode)->toBe('off')->and($this->agentDouble->handled)->toHaveCount(1);

    // Y quien ya compró tampoco es nuevo.
    expect(($this->in)(fn () => AgentAttention::isNewContact($this->contact->forceFill(['orders_count' => 2]), new Conversation)))->toBeFalse();
});

it('cuando el equipo escribe, la IA se pausa en el chat y vuelve sola tras las horas sin mensajes del equipo', function () {
    attentionSettings($this, ['when' => 'always', 'resume_hours' => 6]);
    attentionSays($this, 'Hola');
    expect($this->agentDouble->handled)->toHaveCount(1);
    attentionTeamReplies($this);
    attentionSays($this, 'Gracias, ¿y el envío?');
    expect($this->agentDouble->handled)->toHaveCount(1)->and(attentionChat($this)->ai_hold)->toBe('team');

    $this->travel(7)->hours();
    attentionSays($this, '¿Siguen ahí?');
    $chat = attentionChat($this);
    expect($chat->ai_mode)->toBe('auto')->and($chat->ai_hold)->toBeNull()->and($this->agentDouble->handled)->toBe(['Hola', '¿Siguen ahí?'])
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'ai_mode')->where('actor', 'system')->value('data')))->toBe(['mode' => 'auto', 'reason' => 'resumed']);
});

it('con «al cerrar», la IA vuelve en el siguiente ciclo; lo que una persona eligió en un chat se queda', function () {
    attentionSettings($this, ['when' => 'always', 'resume_hours' => null]);
    attentionSays($this, 'Hola');
    attentionTeamReplies($this);
    $this->travel(3)->days();
    attentionSays($this, 'Hola otra vez');
    expect(attentionChat($this)->ai_mode)->toBe('off')->and(attentionChat($this)->ai_resume_at)->toBeNull();

    $chat = attentionChat($this)->publicId();
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/{$chat}", ['status' => 'closed'])->assertOk();
    attentionSays($this, 'Buenas, otra pregunta');
    expect(attentionChat($this)->ai_mode)->toBe('auto')->and($this->agentDouble->handled)->toBe(['Hola', 'Buenas, otra pregunta']);

    // Una persona apaga la IA en este chat: queda así aunque se cierre y se reabra.
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/{$chat}", ['ai_mode' => 'off'])->assertOk()->assertJsonPath('ai_hold', 'person');
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/{$chat}", ['status' => 'closed'])->assertOk();
    attentionSays($this, '¿Hola?');
    expect(attentionChat($this)->ai_mode)->toBe('off')->and($this->agentDouble->handled)->toHaveCount(2);
});

it('«Devolver a la IA» atiende el mensaje pendiente; «Tomar el chat» lo asigna y pausa la IA', function () {
    attentionSettings($this, ['when' => 'always']);
    attentionSays($this, 'Quiero hablar con alguien');
    $chat = attentionChat($this)->publicId();
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$chat}/handoff", ['reason' => 'manual'])->assertOk()->assertJsonPath('ai_hold', 'handoff');
    attentionSays($this, '¿Alguien?');
    expect($this->agentDouble->handled)->toBe(['Quiero hablar con alguien']);

    // Le devuelven el chat a la IA con «¿Alguien?» sin responder: lo atiende ya y el chat vuelve a seguir los ajustes.
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/{$chat}", ['ai_mode' => 'auto'])->assertOk()
        ->assertJsonPath('ai_mode', 'auto')->assertJsonPath('ai_hold', null)->assertJsonPath('handoff_reason', null);
    expect($this->agentDouble->handled)->toBe(['Quiero hablar con alguien', '¿Alguien?']);

    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$chat}/take")->assertOk()
        ->assertJsonPath('ai_mode', 'off')->assertJsonPath('ai_hold', 'team')->assertJsonPath('assignee.id', $this->owner->publicId());
    expect(collect($this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$chat}")->json('events'))->pluck('kind')->all())
        ->toContain('handoff', 'ai_mode', 'assigned');
});

it('varios mensajes seguidos se contestan una vez, y no se responde lo que ya se respondió', function () {
    attentionSettings($this, ['when' => 'always']);
    Queue::fake([RunConversationAgent::class]);
    attentionSays($this, 'Hola');
    attentionSays($this, 'Quería preguntar');
    attentionSays($this, '¿Tienen rodillos?');
    $jobs = attentionJobs();
    expect($jobs)->toHaveCount(3)->and(array_map(fn ($j) => $j->delay, $jobs))->toBe([5, 5, 5]);
    foreach ($jobs as $job) {
        ($this->in)(fn () => app()->call([$job, 'handle']));
    }
    expect($this->agentDouble->handled)->toBe(['¿Tienen rodillos?']);
});

it('en modo «te sugiere», la sugerencia se ve en el chat hasta que alguien responde', function () {
    attentionSettings($this, ['when' => 'always'], 'assist');
    attentionSays($this, '¿Precio del galón azul?');
    $chat = attentionChat($this);
    $inbound = ($this->in)(fn () => Message::query()->where('conversation_id', $chat->id)->where('direction', 'in')->latest('id')->firstOrFail());
    ($this->in)(fn () => AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id, 'inbound_message_id' => $inbound->id,
        'mode' => 'assist', 'status' => 'suggested', 'suggestion' => 'Está en $141.000 y hay disponible.']));
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$chat->publicId()}")->assertOk()
        ->assertJsonPath('ai_suggestion.text', 'Está en $141.000 y hay disponible.')->assertJsonPath('ai_mode', 'assist');

    attentionTeamReplies($this, 'Está en $141.000 y hay disponible.');
    // Sugerir no pausa la IA: sigue sugiriendo en el próximo mensaje.
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$chat->publicId()}")->assertOk()
        ->assertJsonPath('ai_suggestion', null)->assertJsonPath('ai_mode', 'assist');
});
