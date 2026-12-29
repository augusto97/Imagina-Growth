<?php

declare(strict_types=1);

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Data\ClassificationContext;
use App\Domain\Inbox\Data\InboundClassification;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\SendAutoReply;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Features\Classifiers\ClassifyInboundMessage;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * 0.96.3 (inteligencia.md §6.7 «Saber cuándo parar»): con la IA en pausa porque alguien del equipo ya había atendido, un «gracias» del cliente devolvía el
 * chat a «Necesitan a una persona».
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT1']]])]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'attention' => array_replace(AgentSettings::defaultAttention(), ['when' => 'always']), 'discount_rules' => ['enabled' => false]]));
    // La ausencia encendida: tampoco le sale a quien se despide.
    $settings = (array) ($this->ws->settings ?? []);
    $settings['inbox'] = ['auto_reply' => ['welcome' => ['enabled' => true, 'text' => null], 'away' => ['enabled' => true, 'text' => null], 'reply_minutes' => 30]];
    $this->ws->forceFill(['settings' => $settings])->save();
    Queue::fake();
    $this->n = 0;

    // Llega por el webhook de Meta, como en la vida real.
    $this->writes = function (string|array $what): void {
        $this->n++;
        $this->travel(1)->minutes();
        $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
            'messages' => [['from' => '573001234567', 'id' => 'wamid.BYE'.$this->n, 'timestamp' => (string) now()->getTimestamp(), ...(is_array($what) ? $what : ['type' => 'text', 'text' => ['body' => $what]])]],
        ]]]]]]);
        $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
    };
    $this->chat = fn (): Conversation => ($this->in)(fn () => Conversation::query()->where('contact_id', $this->contact->id)->latest('id')->firstOrFail());
    // Alguien del equipo (o la IA) contesta: el chat deja de esperar. Con una persona, la IA queda en pausa.
    $this->answers = function (string $text, string $who = 'team', array $chat = []): void {
        $this->n++;
        $this->travel(1)->minutes();
        ($this->in)(function () use ($text, $who, $chat) {
            $c = ($this->chat)();
            $m = new Message;
            $m->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'conversation_id' => $c->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'provider_message_id' => 'wamid.ANS'.$this->n, 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'payload' => ['type' => 'text', 'text' => $text],
                'idempotency_key' => $who === 'team' ? null : $who.$this->n, 'created_at' => now(), 'sent_at' => now()])->save();
            ConversationEvent::record($this->ws->id, $c->id, 'message', $who === 'team' ? $this->owner->id : 'ai', ['message' => $m->publicId()]);
            $c->forceFill([...['last_outbound_at' => now(), 'last_message_at' => now(), 'answered_at' => now(), 'awaiting_since' => null],
                ...($who === 'team' ? ['ai_mode' => 'off', 'ai_hold' => 'team', 'ai_resume_at' => now()->addHours(12)] : []), ...$chat])->save();
        });
    };
    $this->waiting = fn (): int => ($this->in)(fn () => app(InboxQuery::class)->badge((string) $this->owner->id, true)['waiting']);
    $this->reads = function (?bool $waits, string $intent = 'other', string $sentiment = 'positive'): void {
        app()->instance(InboundClassifier::class, new class($waits, $intent, $sentiment) implements InboundClassifier
        {
            public function __construct(private ?bool $waits, private string $intent, private string $sentiment) {}

            public function classify(string $workspaceId, string $text, ?ClassificationContext $context = null): InboundClassification
            {
                return new InboundClassification($this->intent, $this->sentiment, 0.9, 'ai', $this->waits);
            }
        });
        $m = ($this->in)(fn () => Message::query()->where('direction', 'in')->latest('id')->firstOrFail());
        app(ClassifyInboundMessage::class)->handle(new InboundMessageReceived($m->workspace_id, $m->id, $m->conversation_id, (string) $m->contact_id, false));
    };
    $this->quiet = fn (): int => ($this->in)(fn () => ConversationEvent::query()->where('kind', 'ai_quiet')->where('actor', 'system')->count());
});

it('si alguien del equipo ya le contestó, una despedida no lo devuelve a «Necesitan a una persona»', function (string|array $bye) {
    ($this->writes)('Hola, ¿tienen talla M?');
    ($this->answers)('Sí, en negro y en blanco. La tienes en la tienda del centro.');
    Queue::fake();

    ($this->writes)($bye);

    $chat = ($this->chat)();
    expect($chat->awaiting_since)->toBeNull()->and($chat->status)->toBe('open')->and($chat->unread_count)->toBeGreaterThan(0)
        ->and(($this->quiet)())->toBe(1);
    Queue::assertNotPushed(RunConversationAgent::class);
    Queue::assertNotPushed(SendAutoReply::class);
    $this->travel(30)->minutes();
    expect(($this->waiting)())->toBe(0);
})->with([
    'gracias' => 'Muchas gracias 🙏', 'ok, gracias' => 'Ok, gracias', 'despedida' => 'Listo, muchas gracias. Feliz tarde', 'al día siguiente' => 'Mil gracias por todo', 'risa' => 'Jajaja',
    'sticker' => [['type' => 'sticker', 'sticker' => ['id' => 'media-1', 'mime_type' => 'image/webp']]],
]);

it('sigue esperando si con eso contesta algo, si falta algo por hacer o si dice que queda atenta', function (string $said, string $now) {
    ($this->writes)('Hola, ¿tienen talla M?');
    ($this->answers)($said);
    ($this->writes)($now);
    $this->travel(5)->minutes();

    expect(($this->chat)()->awaiting_since)->not->toBeNull()->and(($this->waiting)())->toBe(1)->and(($this->quiet)())->toBe(0);
})->with([
    'le preguntaron' => ['Sí. ¿Te la separo?', 'Listo, gracias'], 'se lo ofrecieron' => ['Sí, te la puedo separar hoy', 'Listo, gracias'], 'quedaron de confirmarle' => ['Ya te confirmo en bodega', 'Ok, gracias'],
    'quedaron de revisar' => ['Déjame reviso y te escribo', 'Gracias'], 'queda atenta' => ['Sí hay talla M', 'Gracias, quedo atenta'], 'pregunta' => ['Sí hay talla M', 'Gracias, ¿y cuánto vale?'],
    'un «ok» a una persona puede aceptar algo' => ['Sí hay talla M y sale en 80 mil', 'Ok'], 'pide otra cosa' => ['Sí hay talla M', 'Gracias, quiero dos'], 'saluda otro rato' => ['Sí hay talla M', 'Buenos días'],
]);

it('«¿algo más?» se contesta con «no, eso es todo» y ahí termina', function (string $answer) {
    ($this->writes)('Hola, ¿tienen talla M?');
    ($this->answers)('Sí, ya quedó separada. ¿Te puedo ayudar en algo más?');
    ($this->writes)($answer);

    expect(($this->chat)()->awaiting_since)->toBeNull();
})->with(['No, eso es todo', 'No, gracias', 'Nada más, muy amable', 'Por ahora no']);

it('si ya esperaba por una pregunta, un «gracias» no la borra', function () {
    ($this->writes)('Hola');
    ($this->answers)('Hola, Ana. Cuéntame.');
    ($this->writes)('¿Cuánto vale el envío?');
    $since = ($this->chat)()->awaiting_since;
    ($this->writes)('Gracias');

    expect(($this->chat)()->awaiting_since?->getTimestamp())->toBe($since?->getTimestamp());
    ($this->reads)(false);
    expect(($this->chat)()->awaiting_since)->not->toBeNull();
});

it('un chat cerrado sigue cerrado cuando solo dan las gracias, y se abre si piden algo', function () {
    ($this->writes)('Hola, ¿tienen talla M?');
    ($this->answers)('Sí, ya quedó separada.', chat: ['status' => 'closed', 'resolved_at' => now(), 'unread_count' => 0]);
    // La encuesta que sale sola al cerrar no es algo que se le haya preguntado en la conversación.
    ($this->in)(fn () => (new Message)->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'conversation_id' => ($this->chat)()->id, 'channel' => 'whatsapp',
        'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.CSAT', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'idempotency_key' => 'auto:rating:1',
        'payload' => ['type' => 'interactive', 'text' => '¿Cómo te atendimos?', 'interactive' => ['buttons' => []]], 'created_at' => now(), 'sent_at' => now()])->save());
    Queue::fake();

    ($this->writes)('Muchas gracias, muy amables');

    $chat = ($this->chat)();
    expect($chat->status)->toBe('closed')->and($chat->resolved_at)->not->toBeNull()->and($chat->awaiting_since)->toBeNull()->and($chat->unread_count)->toBe(0);
    Queue::assertNotPushed(RunConversationAgent::class);

    ($this->writes)('¿Y en azul la tienen?');
    expect(($this->chat)()->status)->toBe('open')->and(($this->chat)()->resolved_at)->toBeNull()->and(($this->chat)()->awaiting_since)->not->toBeNull();
    Queue::assertPushed(RunConversationAgent::class, 1);
});

it('con la IA atendiendo sola, la despedida la lee ella; si le toca más tarde, no la despierta', function () {
    ($this->writes)('Hola, ¿tienen talla M?');
    ($this->answers)('Sí, en negro y en blanco.', 'agent:');
    Queue::fake();
    ($this->writes)('Gracias');
    Queue::assertPushed(RunConversationAgent::class, 1);
    expect(($this->chat)()->awaiting_since)->not->toBeNull();

    // «Solo fuera del horario»: a esta hora atiende el equipo.
    ($this->in)(fn () => AgentSettings::query()->firstOrFail()->forceFill(['attention' => array_replace(AgentSettings::defaultAttention(), ['when' => 'out_of_hours'])])->save());
    ($this->answers)('Con gusto.', chat: ['ai_mode' => 'auto', 'ai_hold' => null, 'ai_resume_at' => null]);
    Queue::fake();
    ($this->writes)('Gracias a ustedes');
    Queue::assertNotPushed(RunConversationAgent::class);
    expect(($this->chat)()->awaiting_since)->toBeNull();
});

it('al leerlo con contexto, una despedida con más palabras también sale de la lista', function () {
    ($this->writes)('Hola, ¿tienen talla M?');
    ($this->answers)('Sí hay talla M y sale en 80 mil.');
    ($this->writes)('Ah bueno, mañana paso por allá con mi hermana entonces');
    expect(($this->chat)()->awaiting_since)->not->toBeNull();

    ($this->reads)(false);
    expect(($this->chat)()->awaiting_since)->toBeNull()->and(($this->quiet)())->toBe(1);
    $this->travel(30)->minutes();
    expect(($this->waiting)())->toBe(0);
});

it('al leerlo, sigue esperando si algo no cuadra', function (string|array $now, ?bool $waits, string $intent = 'other', string $sentiment = 'neutral', string $said = 'Sí hay talla M.') {
    ($this->writes)('Hola, ¿tienen talla M?');
    ($this->answers)($said);
    ($this->writes)($now);
    ($this->reads)($waits, $intent, $sentiment);

    expect(($this->chat)()->awaiting_since)->not->toBeNull();
})->with([
    'la lectura dice que espera' => ['Me avisas entonces', true], 'no se sabe' => ['Bueno pues', null], 'se queja' => ['Pésimo servicio, no vuelvo', false, 'complaint'], 'está molesto' => ['Qué lástima con ustedes', false, 'other', 'negative'],
    'preguntó' => ['Bueno, ¿y el sábado abren?', false], 'acepta comprar' => ['Sí claro', false, 'purchase', 'positive', '¿Te la separo?'],
    'mandó una foto' => [['type' => 'image', 'image' => ['id' => 'media-2', 'mime_type' => 'image/jpeg', 'caption' => 'Ahí va, gracias']], false],
]);

it('si la IA ya le dijo que lo atiende una persona, un «ok, gracias» no lo saca de la lista', function () {
    ($this->writes)('Quiero hablar con alguien');
    ($this->answers)('Te comunico con una persona de nuestro equipo; en breve te responde.', 'agent:', ['ai_mode' => 'off', 'ai_hold' => 'handoff', 'handoff_reason' => 'asked_for_person', 'person_since' => now()]);
    ($this->writes)('Ok, gracias');
    ($this->reads)(false);
    $this->travel(30)->minutes();

    expect(($this->waiting)())->toBe(1)->and(($this->chat)()->ai_hold)->toBe('handoff');
    $this->artisan('igr:inbox:settle')->assertSuccessful();
    expect(($this->waiting)())->toBe(1);
});

it('los que quedaron esperando de antes salen de la lista solos, y los que esperan de verdad no', function () {
    ($this->writes)('Hola, ¿tienen talla M?');
    ($this->answers)('Sí hay talla M.');
    ($this->writes)('Gracias');
    // Como quedaba antes de actualizar.
    $wait = fn (array $more = []) => ($this->in)(fn () => ($this->chat)()->forceFill(['awaiting_since' => now(), ...$more])->save());
    $wait();
    $this->artisan('igr:inbox:settle')->assertSuccessful();
    expect(($this->chat)()->awaiting_since)->not->toBeNull(); // acaba de llegar: todavía se está leyendo
    $this->travel(30)->minutes();
    expect(($this->waiting)())->toBe(1);
    $this->artisan('igr:inbox:settle')->assertSuccessful();
    expect(($this->waiting)())->toBe(0);

    // La IA lo había pasado por una falla suya, justo con el «gracias».
    ($this->answers)('Sí, y en azul también.');
    ($this->writes)('Mil gracias');
    $wait(['ai_mode' => 'auto', 'ai_hold' => 'handoff', 'handoff_reason' => 'empty_reply', 'person_since' => now()]);
    $this->travel(30)->minutes();
    $this->artisan('igr:inbox:settle')->assertSuccessful();
    expect(($this->waiting)())->toBe(0)->and(($this->chat)()->ai_hold)->toBeNull()->and(($this->chat)()->ai_mode)->toBe('auto');

    // Una pregunta sin respuesta no se toca.
    ($this->writes)('¿Y cuánto vale?');
    $this->travel(30)->minutes();
    $this->artisan('igr:inbox:settle')->assertSuccessful();
    expect(($this->waiting)())->toBe(1);
});
