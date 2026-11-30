<?php

use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Contracts\KnowledgeRetriever;
use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Knowledge\Support\HybridRetriever;
use App\Domain\Knowledge\Support\KnowledgeVectors;
use App\Domain\Knowledge\Support\MlTextEmbedder;
use App\Domain\Knowledge\Testing\FakeTextEmbedder;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
 * Búsqueda por significado en la biblioteca del agente (0.7.0, inteligencia.md §6.8): vectores del servicio de ML local
 * por trozo (ventanas promediadas), búsqueda híbrida con fusión de rangos y, sin el servicio, la búsqueda por palabras
 * de siempre. Con un embedder de prueba que pone los sinónimos cerca («envío», «domicilio», «despacho»).
 */

const KB_SYNONYMS = [['envio', 'domicilio', 'despacho', 'entrega'], ['pago', 'nequi', 'transferencia', 'tarjeta'], ['garantia', 'devolucion', 'reembolso']];

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    Storage::fake('local');
    $this->embedder = FakeTextEmbedder::install(KB_SYNONYMS);
    $this->source = fn (array $payload) => $this->actingAs($this->owner)->post("{$this->api}/agent/knowledge/sources", $payload, ['Accept' => 'application/json'])
        ->assertCreated()->json('source');
    $this->search = fn (string $q, int $limit = 3) => ($this->in)(fn () => app(KnowledgeRetriever::class)->search($this->ws->id, $q, $limit));
});

it('guarda, compara y promedia los vectores; parte un trozo largo en ventanas con su título', function () {
    $v = [0.6, 0.8, 0.0];
    expect(KnowledgeVectors::unpack(KnowledgeVectors::pack($v)))->toEqualWithDelta($v, 1e-6)
        ->and(strlen(KnowledgeVectors::pack(array_fill(0, 384, 0.1))))->toBe(1536)
        ->and(KnowledgeVectors::dot([1.0, 0.0], [0.6, 0.8]))->toBe(0.6)
        ->and(KnowledgeVectors::mean([[1.0, 0.0], [0.0, 1.0]]))->toEqualWithDelta([M_SQRT1_2, M_SQRT1_2], 1e-9);
    $windows = KnowledgeVectors::windows('Envíos', implode(' ', array_fill(0, 170, 'palabra')), 80);
    expect($windows)->toHaveCount(3)->and($windows[0])->toStartWith('Envíos: palabra')
        ->and(KnowledgeVectors::windows(null, str_repeat('a ', 1000), 80))->toHaveCount(6);
});

it('al leer una fuente calcula el vector de cada trozo y encuentra lo que se pregunta con otras palabras', function () {
    ($this->source)(['kind' => 'faq', 'question' => '¿Hacen envíos?', 'body' => 'Hacemos envíos a todo el país: a Bogotá llega en 2 días hábiles.']);
    ($this->source)(['kind' => 'faq', 'question' => '¿Cómo pago?', 'body' => 'Recibimos Nequi, PSE y tarjeta de crédito.']);

    $chunks = ($this->in)(fn () => KnowledgeChunk::query()->get());
    expect($chunks)->toHaveCount(2)->and($chunks->every(fn ($c) => $c->embedding !== null && $c->embedding_model === 'fake-embedder'))->toBeTrue()
        ->and($this->embedder->calls[0]['kind'])->toBe('passage');

    // «domicilio» no aparece en ningún trozo: por palabras no hay nada, por significado sí.
    $hits = ($this->search)('¿hacen domicilios a Medellín?');
    expect($hits)->not->toBe([])->and($hits[0]->text)->toContain('Hacemos envíos')
        ->and(end($this->embedder->calls)['kind'])->toBe('query');

    // Sin el servicio (o apagada), la de siempre: por palabras.
    $this->embedder->down = true;
    expect(($this->search)('¿hacen domicilios a Medellín?'))->toBe([])
        ->and(($this->search)('¿hacen envíos?')[0]->text)->toContain('Hacemos envíos');
});

it('lo que encuentran las dos búsquedas sube primero y lo lejano por significado no entra', function () {
    ($this->source)(['kind' => 'faq', 'question' => 'Horarios', 'body' => 'Atendemos de lunes a viernes; los envíos salen a las 3 p. m.']);
    ($this->source)(['kind' => 'faq', 'question' => 'Despachos', 'body' => 'Despachamos a todo el país con entrega en 2 días.']);
    ($this->source)(['kind' => 'faq', 'question' => 'Pagos', 'body' => 'Recibimos Nequi y tarjeta.']);

    $hits = ($this->search)('¿cuándo sale mi despacho?');
    $texts = array_map(fn ($h) => $h->text, $hits);
    expect($texts[0])->toContain('Despachamos')
        ->and(implode(' ', $texts))->not->toContain('Nequi');
    expect(app(KnowledgeRetriever::class))->toBeInstanceOf(HybridRetriever::class);
});

it('si el servicio no respondía, los trozos quedan pendientes y el programador los completa después', function () {
    $this->embedder->down = true;
    ($this->source)(['kind' => 'faq', 'question' => '¿Hacen envíos?', 'body' => 'Hacemos envíos a todo el país.']);
    expect(($this->in)(fn () => KnowledgeChunk::query()->whereNull('embedding')->count()))->toBe(1);
    $res = $this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge")->assertOk();
    expect($res->json('semantic'))->toBe(['state' => 'unavailable', 'ready' => 0, 'total' => 1]);

    $this->embedder->down = false;
    expect($this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge")->json('semantic.state'))->toBe('preparing');
    $this->artisan('igr:knowledge:embed')->expectsOutputToContain('Trozos con vector nuevo: 1')->assertSuccessful();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge")->json('semantic'))->toBe(['state' => 'ready', 'ready' => 1, 'total' => 1]);

    // Otro modelo: los vectores viejos se recalculan; apagada, la pantalla lo dice.
    app()->instance(TextEmbedder::class, $other = new FakeTextEmbedder(KB_SYNONYMS, 'otro-modelo'));
    expect($this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge")->json('semantic.state'))->toBe('preparing');
    $this->artisan('igr:knowledge:embed')->assertSuccessful();
    expect(($this->in)(fn () => KnowledgeChunk::query()->value('embedding_model')))->toBe('otro-modelo');
    $other->on = false;
    expect($this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge")->json('semantic.state'))->toBe('off');
});

it('el agente encuentra la respuesta aunque el cliente use otras palabras y no deja una pregunta sin responder', function () {
    ($this->source)(['kind' => 'faq', 'question' => '¿Tienen garantía?', 'body' => 'Si la licencia no te funciona, te devolvemos el dinero dentro de los 30 días.']);
    $account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001']));
    $contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567']));
    $conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
        'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'me devuelven la plata si no sirve'])
        ->reply('Sí, si no te funciona te devolvemos el dinero dentro de los 30 días.');
    $inbound = ($this->in)(fn () => Message::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.1', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
        'payload' => ['type' => 'text', 'text' => '¿si no me sirve me devuelven la plata?'], 'conversation_id' => $conversation->id,
    ]));
    ($this->in)(fn () => app(ConversationAgent::class)->onInbound($conversation->fresh(), $inbound));
    $turn = ($this->in)(fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail());

    expect($turn->status)->toBe('replied')->and($turn->validation['ok'])->toBeTrue()
        ->and($turn->validation['sources'][0]['title'])->toBe('¿Tienen garantía?')
        ->and($turn->tool_calls[0]['output'])->toContain('devolvemos el dinero')
        ->and(($this->in)(fn () => KnowledgeGap::query()->count()))->toBe(0);
});

it('el cliente del servicio de ML: vectores, modelo cargando, modelo distinto y servicio caído', function () {
    config(['igr-predictions.ml.url' => 'http://ml.test', 'igr-predictions.ml.token' => 'tok', 'igr-ai.knowledge.semantic' => true]);
    Cache::flush();
    $ml = new MlTextEmbedder;
    $model = $ml->model();
    $reply = Http::response(['model' => $model, 'dims' => 2, 'vectors' => [[0.6, 0.8]]]);
    $status = Http::response(['status' => 'failed', 'error' => 'OSError: sin red']);
    Http::fake(['ml.test/v1/embed/status' => function () use (&$status) {
        return $status;
    }, 'ml.test/v1/embed' => function () use (&$reply) {
        return $reply;
    }]);

    expect($ml->embed(['hola'], 'query'))->toBe([[0.6, 0.8]]);
    Http::assertSent(fn ($r) => $r->hasHeader('X-IGR-ML-Token', 'tok') && $r['kind'] === 'query' && $r['texts'] === ['hola']);

    $reply = Http::response(['model' => 'otro', 'vectors' => [[1, 0]]]);
    expect($ml->embed(['hola']))->toBeNull()->and($ml->recentlyDown())->toBeFalse();

    $reply = Http::response(['detail' => ['status' => 'loading']], 503);
    expect($ml->embed(['hola']))->toBeNull()->and($ml->recentlyDown())->toBeTrue();
    // Mientras tanto, ni lo intenta: la búsqueda va por palabras sin esperar.
    $reply = Http::response(['model' => $model, 'vectors' => [[1, 0]]]);
    $sent = count(Http::recorded());
    expect($ml->embed(['hola']))->toBeNull()->and(count(Http::recorded()))->toBe($sent);

    Cache::flush();
    expect($ml->status())->toBe(['state' => 'failed', 'error' => 'OSError: sin red']);
    config(['igr-ai.knowledge.semantic' => false]);
    expect($ml->enabled())->toBeFalse()->and($ml->status()['state'])->toBe('off');
});

it('la revisión de la instalación dice cómo está la búsqueda por significado', function () {
    $check = fn () => collect(app(InstallationDoctor::class)->run())->firstWhere('key', 'knowledge.semantic');
    expect($check()->status)->toBe('ok');
    $this->embedder->down = true;
    expect($check()->status)->toBe('warning');
    config(['igr-ai.knowledge.semantic' => false]);
    expect($check()->status)->toBe('info')->and($check()->link)->toBe('pestana=ajustes&seccion=ai');
});
