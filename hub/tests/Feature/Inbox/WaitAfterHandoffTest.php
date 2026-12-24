<?php

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/../Api/ApiHelpers.php';

uses(MessagingFixtures::class);

/*
 * Cuánto lleva esperando un cliente que la IA pasó a una persona (0.88.0, modulos.md M11). Se cuenta desde que la IA lo pasó, aunque
 * ella le siga haciendo compañía: si no, el chat parece recién llegado con cada mensaje y nunca llega a «lleva mucho esperando».
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota')); // miércoles
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->ws->forceFill(['settings' => array_replace((array) $this->ws->fresh()->settings, ['inbox' => [
        'service' => ServiceLevel::normalize(['response' => ['enabled' => true, 'minutes' => 15, 'hours_only' => false, 'reassign' => false]])]])])->save();
    ($this->in)(fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    Queue::fake([WatchResponseTime::class, RunConversationAgent::class]);
});

function wahSays($test, string $text): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

/** La IA contesta unos segundos después, como en la vida real: el traspaso no cae en el mismo segundo que el mensaje. */
function wahAiAnswers($test, int $seconds = 20): void
{
    $job = Queue::pushed(RunConversationAgent::class)->last();
    $test->travel($seconds)->seconds();
    ($test->in)(fn () => app()->call([$job, 'handle']));
}

function wahChat($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->sole());
}

/** Lo que quedó programado, en el orden en que vence: si alguien debe enterarse de que el cliente lleva mucho esperando. */
function wahDue($test): void
{
    foreach (Queue::pushed(WatchResponseTime::class, fn ($job) => ! CarbonImmutable::instance($job->delay)->isFuture()) as $job) {
        ($test->in)(fn () => $job->handle(app(AssignConversation::class)));
    }
}

function wahNotices(): int
{
    return DB::table('notices')->where('kind', 'conversation.response_late')->count();
}

/** La fila de la bandeja: desde cuándo dice que espera y si va tarde. */
function wahRow($test): array
{
    return $test->actingAs($test->owner)->getJson("/api/w/{$test->ws->publicId()}/inbox/conversations")->assertOk()->json('data.0');
}

/** La IA falló al contestar un dato: pide ayuda y sigue haciéndole compañía al cliente (0.24.1). */
function wahAsksForHelp($test): void
{
    wahSays($test, '¿Cuánto vale la pintura azul?');
    FakeAiGateway::install()->reply('');
    wahAiAnswers($test);
}

it('el tiempo máximo de respuesta también cuenta para el chat que la IA le pasa a una persona', function () {
    wahSays($this, 'Quiero hablar con un asesor');
    FakeAiGateway::install()->callTool('handoff_to_human', ['reason' => 'asked_for_person', 'summary' => 'Quiere hablar con un asesor.'])->reply('Claro, ya te comunico con alguien del equipo.');
    wahAiAnswers($this);
    $chat = wahChat($this);
    expect($chat->ai_hold)->toBe('handoff')->and($chat->ai_mode)->toBe('off')->and($chat->person_since?->toIso8601String())->toBe($chat->awaiting_since?->toIso8601String());

    // A los 15 minutos completos de tenerlo, no antes.
    $this->travel(14)->minutes();
    wahDue($this);
    expect(wahNotices())->toBe(0);
    $this->travel(1)->minutes();
    wahDue($this);
    expect(wahNotices())->toBeGreaterThan(0)->and(wahRow($this)['late'])->toBeTrue();
});

it('si la IA lo pasa y le sigue haciendo compañía, el cliente espera desde que lo pasó, no desde su último mensaje', function () {
    wahAsksForHelp($this);
    $chat = wahChat($this);
    $since = CarbonImmutable::parse('2026-11-18 10:00:20', 'America/Bogota')->utc();
    expect($chat->ai_hold)->toBe('handoff')->and($chat->ai_mode)->toBe('auto')->and($chat->person_since?->toIso8601String())->toBe($since->toIso8601String());

    // El cliente sigue escribiendo y ella le contesta: cada respuesta quita `awaiting_since`, y antes el chat parecía recién llegado.
    foreach ([5, 5, 4] as $n => $minutes) {
        $this->travel($minutes)->minutes();
        wahSays($this, ['¿Hay alguien ahí?', '¿Me ayudan con el precio?', 'Sigo aquí'][$n]);
        FakeAiGateway::install()->reply('Sí, ya le avisé al equipo.');
        wahAiAnswers($this, 10);
    }
    expect(wahChat($this)->awaiting_since)->toBeNull()
        ->and(wahRow($this)['waiting_since'])->toBe($since->toIso8601String())
        ->and(wahRow($this)['late'])->toBeFalse();
    $list = fn (int $minutes) => count($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations?view=needs_person&sort=waiting&waited={$minutes}")->assertOk()->json('data'));
    expect($list(14))->toBe(1)->and($list(20))->toBe(0);

    $this->travelTo($since->addMinutes(15));
    wahDue($this);
    expect(wahNotices())->toBeGreaterThan(0)->and(wahRow($this)['late'])->toBeTrue();

    // Vuelve a fallar en el mismo traspaso: es la misma espera, y no se avisa dos veces.
    $told = wahNotices();
    wahSays($this, '¿Entonces?');
    FakeAiGateway::install()->reply('');
    wahAiAnswers($this);
    $this->travel(20)->minutes();
    wahDue($this);
    expect(wahChat($this)->person_since?->toIso8601String())->toBe($since->toIso8601String())->and(wahNotices())->toBe($told);
});

it('tomar el chat no es contestarlo: sigue esperando desde el traspaso hasta que alguien escribe', function () {
    wahAsksForHelp($this);
    $since = wahChat($this)->person_since?->toIso8601String();
    $this->travel(5)->minutes();
    wahSays($this, '¿Hay alguien ahí?');
    FakeAiGateway::install()->reply('Sí, ya le avisé al equipo.');
    wahAiAnswers($this, 10);

    $chat = wahChat($this);
    $url = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$chat->publicId()}";
    $this->actingAs($this->owner)->postJson("{$url}/take")->assertOk();
    expect(wahChat($this)->ai_hold)->toBe('team')->and(wahRow($this)['waiting_since'])->toBe($since);
    $this->travel(15)->minutes();
    wahDue($this);
    expect(wahNotices())->toBeGreaterThan(0);

    $this->actingAs($this->owner)->postJson("{$url}/messages", ['type' => 'text', 'text' => 'Hola Ana, vale $85.000.', 'client_id' => (string) Str::uuid()])->assertSuccessful();
    expect(wahRow($this)['waiting_since'])->toBeNull()->and(wahRow($this)['late'])->toBeFalse();
});

it('apagar la IA en un chat que ella pasó no lo saca de los que esperan', function () {
    wahAsksForHelp($this);
    $since = wahChat($this)->person_since?->toIso8601String();
    $this->travel(5)->minutes();
    wahSays($this, '¿Hay alguien ahí?');
    FakeAiGateway::install()->reply('Sí, ya le avisé al equipo.');
    wahAiAnswers($this, 10);
    $url = "/api/w/{$this->ws->publicId()}/inbox/conversations/".wahChat($this)->publicId();

    $this->actingAs($this->owner)->patchJson($url, ['ai_mode' => 'off'])->assertOk();
    expect(wahChat($this)->ai_hold)->toBe('person')->and(wahRow($this)['waiting_since'])->toBe($since);
});

it('quien contesta con «Que siga la IA» también lo deja atendido', function () {
    wahAsksForHelp($this);
    $url = "/api/w/{$this->ws->publicId()}/inbox/conversations/".wahChat($this)->publicId();
    $this->travel(5)->minutes();
    $this->actingAs($this->owner)->postJson("{$url}/messages", ['type' => 'text', 'text' => 'Vale $85.000.', 'keep_ai' => true, 'client_id' => (string) Str::uuid()])->assertSuccessful();
    $chat = wahChat($this);
    expect($chat->ai_mode)->toBe('auto')->and($chat->ai_hold)->toBeNull()->and($chat->handoff_reason)->toBeNull()->and(wahRow($this)['waiting_since'])->toBeNull();

    // Con la IA ya apagada en el chat no hay nada que siga: es una respuesta como cualquiera.
    ($this->in)(fn () => app(UpdateConversation::class)->handoff($chat, 'asked_for_person', 'ai'));
    $this->actingAs($this->owner)->postJson("{$url}/messages", ['type' => 'text', 'text' => 'Te atiendo yo.', 'keep_ai' => true, 'client_id' => (string) Str::uuid()])->assertSuccessful();
    expect(wahChat($this)->ai_hold)->toBe('team')->and(wahRow($this)['waiting_since'])->toBeNull();
});

it('si el mensaje de la persona no llega, el chat vuelve a esperar desde el traspaso', function () {
    wahAsksForHelp($this);
    $since = wahChat($this)->person_since?->toIso8601String();
    $this->travel(5)->minutes();
    $url = "/api/w/{$this->ws->publicId()}/inbox/conversations/".wahChat($this)->publicId();
    $this->actingAs($this->owner)->postJson("{$url}/messages", ['type' => 'text', 'text' => 'Vale $85.000.', 'client_id' => (string) Str::uuid()])->assertSuccessful();
    ($this->in)(function (): void {
        $message = Message::query()->where('direction', 'out')->latest('id')->firstOrFail();
        $message->forceFill(['status' => 'failed'])->save();
        Undelivered::check($message->id);
    });
    expect(wahRow($this)['waiting_since'])->toBe($since);
});

it('el Inicio, «Hoy», los tableros y la API dicen la misma espera que la bandeja', function () {
    wahAsksForHelp($this);
    $since = wahChat($this)->person_since?->getTimestamp();
    $this->travel(5)->minutes();
    wahSays($this, '¿Hay alguien ahí?');
    FakeAiGateway::install()->reply('Sí, ya le avisé al equipo.');
    wahAiAnswers($this, 10);
    $chat = wahChat($this);
    expect($chat->awaiting_since)->toBeNull();

    $api = "/api/w/{$this->ws->publicId()}";
    $this->actingAs($this->owner);
    expect(CarbonImmutable::parse($this->getJson("{$api}/home/detail?metric=waiting")->assertOk()->json('rows.0.waiting_since'))->getTimestamp())->toBe($since);

    ($this->in)(fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'stage' => 'new', 'stage_changed_at' => now(), 'origin' => 'form',
        'service' => 'Pintura', 'score' => 30, 'temperature' => 'warm', 'score_reasons' => [], 'last_activity_at' => now()]));
    $today = collect($this->getJson("{$api}/leads/today")->assertOk()->json('items'));
    expect($today)->not->toBeEmpty()->and($today->pluck('kind')->unique()->all())->toBe(['reply'])
        ->and($today->map(fn (array $i): int => CarbonImmutable::parse($i['since'])->getTimestamp())->unique()->all())->toBe([$since]);

    $board = $this->postJson("{$api}/boards", ['name' => 'Seguimiento', 'columns' => [['label' => 'Nuevo']]])->assertCreated()->json();
    $this->postJson("{$api}/boards/{$board['id']}/cards", ['contact_id' => $this->contact->publicId(), 'column' => $board['columns'][0]['key']])->assertCreated();
    expect($this->getJson("{$api}/boards/{$board['id']}")->assertOk()->json('columns.0.cards.0.chat.awaiting'))->toBeTrue();

    [$token] = apiToken($this->ws, ['conversations:read']);
    expect(CarbonImmutable::parse($this->getJson('/api/v1/conversations/'.$chat->publicId(), apiHeaders($token))->assertOk()->json('data.waiting_since'))->getTimestamp())->toBe($since);
});

it('al actualizar, los chats que ya estaban pasados saben desde cuándo esperan', function () {
    wahAsksForHelp($this);
    $chat = wahChat($this);
    $since = $chat->person_since?->toDateTimeString();
    // Después del traspaso, la IA le contestó y volvió a pasarlo; antes, una persona ya había atendido otra cosa.
    ($this->in)(function () use ($chat): void {
        ConversationEvent::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id, 'kind' => 'handoff', 'actor' => 'ai', 'data' => [], 'created_at' => now()->addHour()]);
        DB::table('conversations')->where('id', $chat->id)->update(['awaiting_since' => null, 'person_since' => null]);
    });
    $migration = require database_path('migrations/2027_11_19_880304_add_person_since_to_conversations.php');
    $migration->down();
    $migration->up();
    expect(DB::table('conversations')->where('id', $chat->id)->value('person_since'))->toBe($since);
});
