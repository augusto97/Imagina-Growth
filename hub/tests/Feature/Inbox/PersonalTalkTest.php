<?php

use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Data\ClassificationContext;
use App\Domain\Inbox\Data\InboundClassification;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\SendAutoReply;
use App\Domain\Inbox\Jobs\WatchUnansweredChat;
use App\Domain\Inbox\Support\PersonalTalk;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Features\Classifiers\ClassifyInboundMessage;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Una palabra de todos los días no calla a la IA (0.84.0, auditoría C3): «¿Atienden el sábado?», «Busco un regalo para mi mamá» o
 * «Gracias, un abrazo» los escribe cualquier cliente. La IA se calla con quien está marcado como familia, equipo o proveedor, o si
 * al leer el mensaje con su contexto dice, segura, que es una charla personal.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT1']]])]);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'attention' => array_replace(AgentSettings::defaultAttention(), ['when' => 'always']), 'discount_rules' => ['enabled' => false]]));
    Queue::fake();
    $this->answered = new ArrayObject;
    app()->instance(ConversationAgent::class, new class($this->answered) implements ConversationAgent
    {
        public function __construct(private ArrayObject $calls) {}

        public function onInbound(Conversation $conversation, Message $inbound): void
        {
            $this->calls[] = (string) data_get($inbound->payload, 'text');
        }

        public function suggest(Conversation $conversation, ?Message $message = null): ?string
        {
            return null;
        }
    });
});

/** @param array<string, mixed>|null $body */
function talkIn($test, string $id, string $text, string $phone = '573001234567', ?array $body = null)
{
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => $phone, 'profile' => ['name' => 'Cliente']]],
        'messages' => [['from' => $phone, 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), ...($body ?? ['type' => 'text', 'text' => ['body' => $text]])]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

/** Lo que la IA entiende al leer el mensaje con su contexto. */
function talkReads(string $intent, float $confidence): void
{
    app()->instance(InboundClassifier::class, new class($intent, $confidence) implements InboundClassifier
    {
        public function __construct(private string $intent, private float $confidence) {}

        public function classify(string $workspaceId, string $text, ?ClassificationContext $context = null): InboundClassification
        {
            return new InboundClassification($this->intent, 'neutral', $this->confidence, 'ai');
        }
    });
}

function talkClassify($test): Conversation
{
    $m = ($test->in)(fn () => Message::query()->where('direction', 'in')->latest('id')->firstOrFail());
    app(ClassifyInboundMessage::class)->handle(new InboundMessageReceived($m->workspace_id, $m->id, $m->conversation_id, (string) $m->contact_id, false));

    return ($test->in)(fn () => Conversation::query()->findOrFail($m->conversation_id));
}

/** Sin IA y con la bienvenida encendida. */
function talkWelcomeOnly($test): void
{
    ($test->in)(fn () => AgentSettings::query()->update(['enabled' => false]));
    $settings = (array) ($test->ws->fresh()->settings ?? []);
    $settings['inbox'] = ['auto_reply' => ['welcome' => ['enabled' => true, 'text' => null], 'away' => ['enabled' => true, 'text' => null], 'reply_minutes' => 30]];
    $test->ws->forceFill(['settings' => $settings])->save();
}

function talkAgent($test, int $waited = 0): void
{
    $m = ($test->in)(fn () => Message::query()->where('direction', 'in')->latest('id')->firstOrFail());
    ($test->in)(fn () => app()->call([new RunConversationAgent($m->workspace_id, (string) $m->conversation_id, $m->id, $waited), 'handle']));
}

it('despierta a la IA y a quien vigila que responda, digan lo que digan las palabras', function (string $text) {
    talkIn($this, 'wamid.P1', $text)->assertOk();
    Queue::assertPushed(RunConversationAgent::class, 1);
    Queue::assertPushed(WatchUnansweredChat::class, 1);
})->with([
    'Hola', 'Hola, buenas tardes', 'Hola, ¿cómo estás?', 'Hola buenas, qué más', '¿Atienden el sábado?', '¿Abren el domingo?', 'Busco un regalo para mi mamá',
    'Necesito una crema para bebé', 'Quiero algo para mi papá', '¿Tienen zapatos para mi mamá?', 'Jaja sí, el azul', '¿Me puedes llamar? Llámame por favor',
    'Gracias, un abrazo', 'La cita es para mi hermana', 'Listo, ya voy', 'Es para un cumpleaños de mi prima el sábado',
]);

it('sin la IA, quien escribe una frase así también recibe la bienvenida', function () {
    talkWelcomeOnly($this);
    talkIn($this, 'wamid.P2', '¿Atienden el sábado?')->assertOk();
    Queue::assertPushed(SendAutoReply::class, 1);
    Queue::assertNotPushed(RunConversationAgent::class);
});

it('nunca les responde a familia, equipo o proveedores marcados, aunque pregunten un precio', function (string $relationship) {
    ($this->in)(fn () => $this->contact->forceFill(['relationship' => $relationship])->save());
    talkIn($this, 'wamid.P3', '¿Cuánto cuesta el curso? Mándame el precio, mi amor')->assertOk();
    Queue::assertNotPushed(RunConversationAgent::class);
    Queue::assertNotPushed(WatchUnansweredChat::class);
    Queue::assertNotPushed(SendAutoReply::class);
    talkReads('purchase', 0.95);
    talkClassify($this);
    talkAgent($this);
    Queue::assertNotPushed(RunConversationAgent::class);
    expect($this->answered)->toHaveCount(0);
})->with(['personal', 'team', 'supplier']);

it('si al leerlo con su contexto es una charla personal, segura, la IA no responde y nadie recibe «espera respuesta»', function () {
    talkIn($this, 'wamid.P4', 'Mija, ¿cómo te fue? Llámame cuando salgas')->assertOk();
    talkReads('personal', 0.9);
    $chat = talkClassify($this);
    talkAgent($this);
    expect($this->answered)->toHaveCount(0)->and(($this->in)(fn () => PersonalTalk::inChat($chat)))->toBeTrue()->and((array) $chat->labels)->toContain(ClassifyInboundMessage::PERSONAL_LABEL);
    $this->travel(5)->minutes();
    $m = ($this->in)(fn () => Message::query()->where('direction', 'in')->firstOrFail());
    ($this->in)(fn () => (new WatchUnansweredChat($this->ws->id, $chat->id, $m->id))->handle());
    expect(($this->in)(fn () => Notice::query()->where('kind', 'conversation.no_reply')->count()))->toBe(0);
});

it('si el equipo dijo «No, es cliente», la IA le responde aunque la charla suene personal', function () {
    ($this->in)(fn () => $this->contact->forceFill(['relationship' => 'customer'])->save());
    talkIn($this, 'wamid.P10', '¿Cómo te fue con la familia? Un abrazo')->assertOk();
    talkReads('personal', 0.9);
    talkClassify($this);
    talkAgent($this);
    expect($this->answered)->toHaveCount(1);
});

it('si no está segura de que sea personal, responde', function (string $intent, float $confidence) {
    talkIn($this, 'wamid.P5', 'Hola, ¿cómo estás?')->assertOk();
    talkReads($intent, $confidence);
    talkClassify($this);
    talkAgent($this);
    expect($this->answered->getArrayCopy())->toBe(['Hola, ¿cómo estás?']);
})->with(['otra cosa' => ['other', 0.9], 'personal, sin seguridad' => ['personal', 0.6]]);

it('lo que suena a familia espera unos segundos a que se lea con su contexto, y si nadie lo leyó, responde', function () {
    talkIn($this, 'wamid.P6', 'Busco un regalo para mi mamá')->assertOk();
    talkAgent($this);
    expect($this->answered)->toHaveCount(0);
    // Vuelve a mirar, con tope.
    Queue::assertPushed(RunConversationAgent::class, fn (RunConversationAgent $job) => $job->waited === 1);
    talkAgent($this, 3);
    expect($this->answered)->toHaveCount(1);
});

it('una nota de voz que corrige una charla personal despierta a la IA y al vigilante una vez', function () {
    talkIn($this, 'wamid.P7', 'Mija, ¿vienes el domingo?')->assertOk();
    talkReads('personal', 0.95);
    talkClassify($this);
    // La nota de voz llega sin texto: mientras no se escuche, el chat sigue como estaba.
    talkIn($this, 'wamid.P8', '', body: ['type' => 'audio', 'audio' => ['id' => 'MEDIA1', 'mime_type' => 'audio/ogg', 'voice' => true]])->assertOk();
    expect(($this->in)(fn () => PersonalTalk::inChat(Conversation::query()->firstOrFail())))->toBeTrue();
    talkAgent($this);
    expect($this->answered)->toHaveCount(0);
    $before = [Queue::pushed(RunConversationAgent::class)->count(), Queue::pushed(WatchUnansweredChat::class)->count()];
    ($this->in)(fn () => tap(Message::query()->latest('id')->firstOrFail(), fn (Message $m) => $m->forceFill(['payload' => [...(array) $m->payload, 'transcript' => ['text' => 'Oye, y quiero comprar el curso, ¿cuánto vale?', 'status' => 'done']]])->save()));
    talkReads('purchase', 0.92);
    talkClassify($this);
    expect([Queue::pushed(RunConversationAgent::class)->count(), Queue::pushed(WatchUnansweredChat::class)->count()])->toBe([$before[0] + 1, $before[1] + 1]);
    talkAgent($this);
    expect($this->answered)->toHaveCount(1);
    // Leerlo otra vez no lo despierta de nuevo.
    talkClassify($this);
    expect(Queue::pushed(RunConversationAgent::class)->count())->toBe($before[0] + 1);
});

it('la bienvenida no le llega a quien, al leerlo bien, es de la familia', function () {
    talkWelcomeOnly($this);
    talkIn($this, 'wamid.P9', 'Hola mija, ¿cómo estás? Te quiero')->assertOk();
    $job = Queue::pushed(SendAutoReply::class)->first();
    expect($job)->not->toBeNull()->and((int) $job->delay)->toBeGreaterThan(0);
    talkReads('personal', 0.93);
    talkClassify($this);
    ($this->in)(fn () => app()->call([$job, 'handle']));
    expect(($this->in)(fn () => Message::query()->where('direction', 'out')->count()))->toBe(0);
});
