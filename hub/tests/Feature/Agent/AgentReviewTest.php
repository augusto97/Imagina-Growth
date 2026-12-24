<?php

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\DefaultMessageDispatcher;
use App\Domain\Notices\Models\Notice;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * El revisor en temas delicados (0.22.0, docs/diseno/acciones-revisor.md §3.3 y §4): con el revisor encendido, en
 * automático la respuesta de un tema delicado espera la aprobación de una persona (al cliente le sale el texto de
 * espera); aprobar la envía una vez, cambiarla cuenta como respuesta del equipo, descartarla deja el chat con la persona
 * y al vencer pasa el chat o la envía. En sugerencia solo se marca. De punta a punta con el webhook de Meta.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class, RememberConversation::class, LearnFromTeam::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->push = FakePushNotifier::install();
    $this->graph = [];
    Http::fake(['graph.test/*' => function (HttpRequest $request) {
        $this->graph[] = json_decode($request->body(), true);

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
    }]);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false],
        'review' => ['enabled' => true]]));
});

function reviewSays($test, string $text, string $from = '573001234567'): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => $from, 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);

    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

/** @return list<string> los textos que salieron por la Cloud API */
function reviewSent($test): array
{
    // Sin el «escribiendo…» ni las marcas de leído: solo los mensajes.
    $messages = array_filter($test->graph, fn (array $m) => in_array($m['type'] ?? null, ['text', 'interactive'], true));

    return array_values(array_map(fn (array $m) => (string) ($m['text']['body'] ?? $m['interactive']['body']['text'] ?? ''), $messages));
}

/** @param array<string, mixed> $review */
function reviewRules($test, array $review, ?string $mode = null): void
{
    ($test->in)(fn () => AgentSettings::query()->whereKey($test->ws->id)->update(array_filter([
        'review' => json_encode($review), 'default_mode' => $mode,
    ])));
}

/** El cliente pide un reembolso y la respuesta queda esperando la aprobación. */
function refundHeld($test, string $reply = 'Lamento mucho lo de tu pedido. Ya te ayudo con el reembolso.'): AgentTurn
{
    FakeAiGateway::install()->reply($reply);
    reviewSays($test, 'Quiero un reembolso, el producto llegó roto');

    return ($test->in)(fn () => AgentTurn::query()->where('approval_status', 'pending')->sole());
}

function reviewConversation($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->sole());
}

it('en automático un reembolso no sale: espera la aprobación, el cliente recibe la espera y el equipo un aviso', function () {
    $ai = FakeAiGateway::install()->reply('Lamento mucho lo de tu pedido. Ya te ayudo con el reembolso.');
    reviewSays($this, 'Quiero un reembolso, el producto llegó roto');

    expect(reviewSent($this))->toBe(['Déjame revisarlo con el equipo y ya te respondo.']);
    $turn = ($this->in)(fn () => AgentTurn::query()->sole());
    expect($turn->status)->toBe('awaiting_approval')->and($turn->approval_status)->toBe('pending')->and($turn->approval_topic)->toBe('refund')
        ->and($turn->suggestion)->toBe('Lamento mucho lo de tu pedido. Ya te ayudo con el reembolso.')
        ->and($turn->reply_message_id)->toBeNull()
        ->and($turn->approval_due_at->diffInMinutes(now(), true))->toBeGreaterThan(14.0)->toBeLessThan(16.0);
    $c = reviewConversation($this);
    expect($c->ai_hold)->toBe('review')->and($c->ai_review_turn_id)->toBe($turn->id);
    // El modelo tiene la herramienta y la lista de temas en sus reglas.
    expect($ai->requests[0]['tools'])->toContain('request_review')
        ->and($ai->requests[0]['request']->system)->toContain('Temas que revisa una persona')->toContain('- refund: Reembolso')->toContain('- legal: Tema legal');
    $notice = ($this->in)(fn () => Notice::query()->where('kind', 'agent.review')->sole());
    expect($notice->title)->toEndWith(': la IA espera tu aprobación (Reembolso)')->and($notice->url)->toContain('bandeja/'.$c->publicId())->and($notice->subject_id)->toBe($c->id);
    expect(collect($this->push->sent)->pluck('actions')->flatten(1)->pluck('action')->all())->toContain('review');
    // El evento lleva el tema; el título solo en los temas propios.
    expect(($this->in)(fn () => ConversationEvent::query()->where('kind', 'review_requested')->sole()->data))->toBe(['turn' => $turn->publicId(), 'topic' => 'refund']);

    // El cliente vuelve a escribir: la IA no responde encima ni repite la espera, y la revisión queda «desactualizada».
    $calls = count($ai->requests);
    reviewSays($this, '¿Hola?');
    expect(count($ai->requests))->toBe($calls)->and(reviewSent($this))->toHaveCount(1);
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->assertOk();
    expect($detail->json('ai_review.turn'))->toBe($turn->publicId())->and($detail->json('ai_review.stale'))->toBeTrue()
        ->and($detail->json('ai_review.text'))->toBe('Lamento mucho lo de tu pedido. Ya te ayudo con el reembolso.')
        ->and($detail->json('ai_review.topic_title'))->toBe('Reembolso');
});

it('aprobar envía una vez como mensaje de la persona y la IA sigue; aprobar otra vez responde 409', function () {
    $turn = refundHeld($this);
    $c = reviewConversation($this);

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve")->assertOk()->assertExactJson(['ok' => true]);
    expect(reviewSent($this))->toBe(['Déjame revisarlo con el equipo y ya te respondo.', 'Lamento mucho lo de tu pedido. Ya te ayudo con el reembolso.']);
    $fresh = ($this->in)(fn () => $turn->fresh());
    expect($fresh->approval_status)->toBe('approved')->and($fresh->approved_by)->toBe($this->owner->id)->and($fresh->approved_at)->not->toBeNull();
    $c = $c->fresh();
    expect($c->ai_hold)->toBeNull()->and($c->ai_review_turn_id)->toBeNull()->and($c->ai_mode)->toBe('auto');
    $out = ($this->in)(fn () => Message::query()->where('direction', 'out')->orderByDesc('id')->first());
    expect($out->idempotency_key)->not->toStartWith('agent:');
    Queue::assertNotPushed(LearnFromTeam::class);

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve")
        ->assertStatus(409)->assertJsonPath('error', 'resolved');
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/discard")->assertStatus(409);
    expect(reviewSent($this))->toHaveCount(2);

    // Con la revisión resuelta, la IA vuelve a atender el chat.
    FakeAiGateway::install()->reply('Con gusto, Ana.');
    reviewSays($this, 'Gracias');
    expect(last(reviewSent($this)))->toBe('Con gusto, Ana.');
});

it('si el cliente escribió después, aprobar tal cual no envía (stale); con el texto cambiado sí', function () {
    $turn = refundHeld($this);
    $c = reviewConversation($this);
    reviewSays($this, 'Mejor que me cambien el producto');

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve")->assertOk()->assertExactJson(['stale' => true]);
    expect(reviewSent($this))->toHaveCount(1)
        ->and(($this->in)(fn () => $turn->fresh()->approval_status))->toBe('pending')
        ->and($c->fresh()->ai_review_turn_id)->toBe($turn->id);

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve", ['text' => 'Claro, Ana: te cambiamos el producto.'])
        ->assertOk()->assertExactJson(['ok' => true]);
    expect(last(reviewSent($this)))->toBe('Claro, Ana: te cambiamos el producto.')
        ->and(($this->in)(fn () => $turn->fresh()->approval_status))->toBe('edited');
});

it('aprobar con cambios envía el texto de la persona y cuenta como respuesta del equipo', function () {
    $turn = refundHeld($this);
    $c = reviewConversation($this);

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve", ['text' => 'Ana, ya pedí tu reembolso: te escribo cuando quede.'])->assertOk();
    expect($res->json('ok'))->toBeTrue()
        ->and(last(reviewSent($this)))->toBe('Ana, ya pedí tu reembolso: te escribo cuando quede.')
        ->and(($this->in)(fn () => $turn->fresh()->approval_status))->toBe('edited');
    Queue::assertPushed(LearnFromTeam::class, fn ($job) => $job->turnId === $turn->id);
});

it('aprobar con un texto largo lo manda en varios mensajes, y con más de cinco no sale y sigue esperando (0.85.0)', function () {
    $turn = refundHeld($this);
    $c = reviewConversation($this);
    $approve = fn (string $text) => $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve", ['text' => $text]);

    $approve(str_repeat('a', 4096 * 5 + 10))->assertUnprocessable()->assertJsonPath('message', 'Es muy largo: sobran 10 letras. Salen 5 mensajes seguidos como mucho.');
    expect(reviewSent($this))->toHaveCount(1)->and(($this->in)(fn () => $turn->fresh()->approval_status))->toBe('pending');

    $text = trim(str_repeat("Ana, así queda tu reembolso y esto es lo que sigue.\n", 100)); // 5.199 letras
    $approve($text)->assertOk();
    expect(implode("\n", array_slice(reviewSent($this), 1)))->toBe($text)->and(reviewSent($this))->toHaveCount(3)
        ->and(($this->in)(fn () => $turn->fresh()->approval_status))->toBe('edited');
});

it('aprobada y salió a medias: lo que espera es lo que faltó, igual o corregido (0.85.0)', function (?string $fixed) {
    $first = trim(str_repeat("Ana, así queda tu reembolso y esto es lo que sigue.\n", 78)); // 4.055 letras: no cabe nada más
    $rest = 'El dinero llega a tu cuenta el lunes por la tarde, antes de las seis.';
    $turn = refundHeld($this, 'Listo.');
    ($this->in)(fn () => $turn->forceFill(['suggestion' => $first."\n\n".$rest])->save());
    $c = reviewConversation($this);
    $approve = fn (array $body = []) => $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve", $body);
    // El número queda en pausa entre los dos mensajes.
    app()->instance(MessageDispatcher::class, new class(app(DefaultMessageDispatcher::class)) implements MessageDispatcher
    {
        public function __construct(private readonly MessageDispatcher $real) {}

        public function dispatch(OutboundMessage $message): DispatchResult
        {
            return str_ends_with((string) $message->idempotencyKey, ':2') ? DispatchResult::denied('channel_unavailable') : $this->real->dispatch($message);
        }
    });
    $approve()->assertUnprocessable()->assertJsonPath('rest', $rest);
    expect(array_slice(reviewSent($this), 1))->toBe([$first]);
    $review = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->assertOk()->json('ai_review');
    expect($review['text'])->toBe($rest);

    app()->forgetInstance(MessageDispatcher::class);
    $approve($fixed !== null ? ['text' => $fixed] : [])->assertOk();
    expect(array_slice(reviewSent($this), 1))->toBe([$first, $fixed ?? $rest])
        ->and(($this->in)(fn () => $turn->fresh()->approval_status))->toBe($fixed !== null ? 'edited' : 'approved');
})->with(['igual' => [null], 'corregido' => ['El dinero llega a tu cuenta el martes.']]);

it('descartar no envía nada y deja el chat con la persona', function () {
    $turn = refundHeld($this);
    $c = reviewConversation($this);

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/discard")->assertOk()->assertExactJson(['ok' => true]);
    expect(reviewSent($this))->toHaveCount(1)
        ->and(($this->in)(fn () => $turn->fresh()->approval_status))->toBe('discarded');
    $c = $c->fresh();
    expect($c->ai_hold)->toBe('team')->and($c->ai_mode)->toBe('off')->and($c->ai_review_turn_id)->toBeNull();
    // Vencer después no hace nada.
    $this->travel(20)->minutes();
    $this->artisan('igr:agent:reviews')->assertSuccessful();
    expect(reviewSent($this))->toHaveCount(1);
});

it('si el equipo escribe en el chat, la revisión queda descartada', function () {
    $turn = refundHeld($this);
    $c = reviewConversation($this);

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/messages", ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => 'Hola Ana, ya reviso tu caso.'])
        ->assertCreated();
    expect(($this->in)(fn () => $turn->fresh()->approval_status))->toBe('discarded')
        ->and($c->fresh()->ai_review_turn_id)->toBeNull()->and($c->fresh()->ai_hold)->toBe('team');
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve")->assertStatus(409);
});

it('al vencer, por defecto pasa el chat al equipo sin enviar la respuesta', function () {
    $turn = refundHeld($this);
    $this->travel(16)->minutes();
    $this->artisan('igr:agent:reviews')->assertSuccessful();

    expect(reviewSent($this))->toBe(['Déjame revisarlo con el equipo y ya te respondo.', 'Te comunico con una persona de nuestro equipo; en breve te responde.'])
        ->and(($this->in)(fn () => $turn->fresh()->approval_status))->toBe('expired');
    $c = reviewConversation($this);
    expect($c->ai_hold)->toBe('handoff')->and($c->handoff_reason)->toBe('review_timeout')->and($c->ai_review_turn_id)->toBeNull();
    // Correr otra vez no repite nada.
    $this->artisan('igr:agent:reviews')->assertSuccessful();
    expect(reviewSent($this))->toHaveCount(2);
});

it('al vencer con «enviarla», sale la respuesta tal cual; si el cliente escribió después, pasa el chat', function () {
    reviewRules($this, ['enabled' => true, 'on_timeout' => 'send', 'timeout_minutes' => 5]);
    $turn = refundHeld($this);
    expect($turn->approval_due_at->diffInMinutes(now(), true))->toBeLessThan(6.0);
    $this->travel(6)->minutes();
    $this->artisan('igr:agent:reviews')->assertSuccessful();

    expect(last(reviewSent($this)))->toBe('Lamento mucho lo de tu pedido. Ya te ayudo con el reembolso.');
    $fresh = ($this->in)(fn () => $turn->fresh());
    expect($fresh->approval_status)->toBe('expired')->and($fresh->reply_message_id)->not->toBeNull()
        ->and(reviewConversation($this)->ai_hold)->toBeNull()
        ->and(($this->in)(fn () => Notice::query()->where('kind', 'agent.review_expired')->sole()->title))->toMatch('/^Venció la revisión: la IA le respondió a .+ \(Reembolso\)$/u');

    // Otra revisión, pero el cliente escribe mientras tanto: ya no contesta lo último y pasa el chat.
    $this->travel(31)->minutes();
    $second = refundHeld($this, 'Te ayudo con el reembolso, Ana.');
    reviewSays($this, 'Ya me llegó otro, olvídalo');
    $this->travel(6)->minutes();
    $this->artisan('igr:agent:reviews')->assertSuccessful();
    expect(reviewSent($this))->not->toContain('Te ayudo con el reembolso, Ana.')
        ->and(($this->in)(fn () => $second->fresh()->approval_status))->toBe('expired')
        ->and(reviewConversation($this)->handoff_reason)->toBe('review_timeout');
});

it('con el revisor apagado nada cambia', function () {
    reviewRules($this, ['enabled' => false]);
    $ai = FakeAiGateway::install()->reply('Lamento mucho lo de tu pedido. Ya te ayudo con el reembolso.');
    reviewSays($this, 'Quiero un reembolso, el producto llegó roto');

    expect(reviewSent($this))->toBe(['Lamento mucho lo de tu pedido. Ya te ayudo con el reembolso.'])
        ->and($ai->requests[0]['tools'])->not->toContain('request_review')
        ->and($ai->requests[0]['request']->system)->not->toContain('Temas que revisa una persona');
    $turn = ($this->in)(fn () => AgentTurn::query()->sole());
    expect($turn->status)->toBe('replied')->and($turn->approval_topic)->toBeNull()->and($turn->approval_status)->toBeNull()
        ->and(reviewConversation($this)->ai_hold)->toBeNull();
});

it('en sugerencia solo marca la respuesta con el tema', function () {
    reviewRules($this, ['enabled' => true], 'assist');
    FakeAiGateway::install()->reply('Lamento mucho lo de tu pedido. Ya te ayudo con el reembolso.');
    reviewSays($this, 'Quiero un reembolso, el producto llegó roto');

    expect(reviewSent($this))->toBe([]);
    $turn = ($this->in)(fn () => AgentTurn::query()->sole());
    expect($turn->status)->toBe('suggested')->and($turn->approval_topic)->toBe('refund')->and($turn->approval_status)->toBeNull();
    $c = reviewConversation($this);
    expect($c->ai_hold)->toBeNull()->and($c->ai_review_turn_id)->toBeNull();
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->assertOk();
    expect($detail->json('ai_suggestion.approval_topic'))->toBe('refund')->and($detail->json('ai_review'))->toBeNull();
});

it('«Pruébalo» dice que la respuesta esperaría aprobación: validation.review con el título solo en los temas propios', function () {
    FakeAiGateway::install()->reply('Lamento mucho lo de tu pedido. Ya te ayudo con el reembolso.');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => 'Quiero un reembolso, el producto llegó roto']]])->assertOk();
    expect($res->json('reply'))->toBe('Lamento mucho lo de tu pedido. Ya te ayudo con el reembolso.')
        ->and($res->json('validation.review'))->toBe(['topic' => 'refund'])
        ->and(reviewSent($this))->toBe([]);

    reviewRules($this, ['enabled' => true, 'custom' => [['key' => 'mayoristas', 'title' => 'Precios al por mayor', 'description' => 'pide precios para más de 100 unidades']]]);
    FakeAiGateway::install()->callTool('request_review', ['topic' => 'mayoristas', 'why' => 'Pide 200 galones'])->reply('Para 200 galones te doy un precio especial.');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => 'Necesito 200 galones, ¿qué precio me dan?']]])->assertOk();
    expect($res->json('validation.review'))->toBe(['topic' => 'mayoristas', 'title' => 'Precios al por mayor']);
});

it('el modelo pide la revisión de un tema propio; el porqué va sin datos personales', function () {
    reviewRules($this, ['enabled' => true, 'topics' => ['complaint' => false, 'refund' => false, 'legal' => true, 'health' => false],
        'custom' => [['key' => 'mayoristas', 'title' => 'Precios al por mayor', 'description' => 'pide precios para más de 100 unidades']],
        'hold_text' => 'Un momento, lo reviso con el equipo.']);
    $ai = FakeAiGateway::install()
        ->callTool('request_review', ['topic' => 'mayoristas', 'why' => 'Pide 200 galones; escribe a ana@ejemplo.com'])
        ->reply('Para 200 galones te puedo dar un precio especial.');
    reviewSays($this, 'Necesito 200 galones para una obra, ¿qué precio me dan?');

    expect($ai->requests[0]['request']->system)->toContain('- mayoristas: Precios al por mayor (pide precios para más de 100 unidades)')
        ->not->toContain('- refund:')
        ->and(reviewSent($this))->toBe(['Un momento, lo reviso con el equipo.']);
    $c = reviewConversation($this);
    $review = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->assertOk()->json('ai_review');
    expect($review['topic'])->toBe('mayoristas')->and($review['topic_title'])->toBe('Precios al por mayor')
        ->and($review['why'])->toContain('200 galones')->not->toContain('ana@ejemplo.com');

    expect(($this->in)(fn () => ConversationEvent::query()->where('kind', 'review_requested')->sole()->data))->toMatchArray(['topic' => 'mayoristas', 'title' => 'Precios al por mayor']);
    // Y la historia del chat lo dice con el nombre que le puso el negocio (0.90.0).
    $events = $this->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->json('events');
    expect(collect($events)->firstWhere('kind', 'review_requested')['data'])->toBe(['topic' => 'mayoristas', 'title' => 'Precios al por mayor']);

    // Un tema apagado no retiene aunque el mensaje lo diga.
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve")->assertOk();
    FakeAiGateway::install()->reply('Claro, te ayudo con eso.');
    reviewSays($this, 'Y también quiero un reembolso del pedido anterior');
    expect(last(reviewSent($this)))->toBe('Claro, te ayudo con eso.');
});

it('«Preparar otra respuesta» deja la nueva esperando aprobación y la anterior reemplazada', function () {
    $old = refundHeld($this);
    $c = reviewConversation($this);
    FakeAiGateway::install()->reply('Ana, siento mucho lo del producto roto. Ya revisamos tu reembolso.');

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/regenerate")->assertOk()->assertExactJson(['ok' => true]);
    $review = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->assertOk()->json('ai_review');
    expect($review['text'])->toBe('Ana, siento mucho lo del producto roto. Ya revisamos tu reembolso.')
        ->and($review['topic'])->toBe('refund')
        ->and(reviewSent($this))->toHaveCount(1)
        ->and(($this->in)(fn () => $old->fresh()->approval_status))->toBe('replaced');
    $new = ($this->in)(fn () => AgentTurn::query()->where('approval_status', 'pending')->sole());
    expect($c->fresh()->ai_review_turn_id)->toBe($new->id)->and($new->status)->toBe('awaiting_approval')->and($new->approval_due_at)->not->toBeNull();

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve")->assertOk();
    expect(last(reviewSent($this)))->toBe('Ana, siento mucho lo del producto roto. Ya revisamos tu reembolso.');
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/regenerate")->assertStatus(409);
});

it('«Preparar otra respuesta» mientras la IA ya trabaja en ese chat lo dice enseguida y deja la de antes', function () {
    $old = refundHeld($this);
    $c = reviewConversation($this);
    $ai = FakeAiGateway::install()->reply('Otra respuesta.');
    $busy = Cache::lock('igr-agent:conversation:'.$c->id, 60);
    expect($busy->get())->toBeTrue();
    $started = microtime(true);

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/regenerate")
        ->assertStatus(422)->assertJsonPath('message', 'La IA ya está preparando una respuesta en este chat. Espera unos segundos.');
    expect(microtime(true) - $started)->toBeLessThan(5.0)->and($ai->requests)->toBe([])
        ->and(($this->in)(fn () => $old->fresh()->approval_status))->toBe('pending');

    $busy->release();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/regenerate")->assertOk();
});

it('si la IA no pudo preparar otra, dice por qué', function () {
    refundHeld($this);
    $c = reviewConversation($this);
    FakeAiGateway::install()->failWith('budget');

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/regenerate")
        ->assertStatus(422)->assertJsonPath('message', 'Este mes ya se usó todo el cupo de IA de tu plan. Vuelve el mes que viene o mejora tu plan.');
});

it('la bandeja filtra las que esperan aprobación y las pone primero en «Necesita a una persona»', function () {
    FakeAiGateway::install()->reply('Hola, ¿en qué te ayudo?');
    reviewSays($this, 'Hola', '573109998877');
    refundHeld($this);
    $c = reviewConversation($this);

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?ai_review=1")->assertOk();
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([$c->publicId()])
        ->and($list->json('data.0.ai_review.topic'))->toBe('refund')
        ->and($list->json('data.0.ai_review'))->not->toHaveKey('text')
        ->and($list->json('counts.ai_review'))->toBe(1);
    $needs = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?view=needs_person")->assertOk();
    expect($needs->json('data.0.id'))->toBe($c->publicId())->and($needs->json('counts.needs_person'))->toBeGreaterThanOrEqual(1);
    $all = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations")->assertOk();
    expect(collect($all->json('data'))->firstWhere('id', '!=', $c->publicId())['ai_review'])->toBeNull();
});

it('un agente con acceso al chat puede aprobar; sin acceso, 404', function () {
    refundHeld($this);
    $c = reviewConversation($this);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    // Sin asignar, un agente no ve el chat.
    $this->actingAs($agent)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve")->assertNotFound();
    $c->forceFill(['assignee_id' => $agent->id])->save();
    $this->actingAs($agent)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve")->assertOk()->assertJsonPath('ok', true);
});

it('«Desempeño» cuenta las revisiones y la mediana de minutos hasta aprobarlas', function () {
    refundHeld($this);
    $c = reviewConversation($this);
    $this->travel(4)->minutes();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/ai-review/approve")->assertOk();
    $this->travel(31)->minutes();
    refundHeld($this, 'Te ayudo con el reembolso.');
    $this->travel(16)->minutes();
    $this->artisan('igr:agent:reviews')->assertSuccessful();

    $reviews = $this->actingAs($this->owner)->getJson("{$this->api}/agent/performance")->assertOk()->json('reviews');
    expect($reviews['requested'])->toBe(2)->and($reviews['approved'])->toBe(1)->and($reviews['expired'])->toBe(1)
        ->and($reviews['edited'])->toBe(0)->and($reviews['discarded'])->toBe(0)
        ->and((float) $reviews['median_minutes'])->toBe(4.0);
});

it('el estudio guarda el revisor en el borrador con sus valores válidos', function () {
    $settings = $this->actingAs($this->owner)->getJson("{$this->api}/agent/settings")->assertOk()->json('settings');
    $base = array_diff_key($settings, array_flip(['scope', 'policies', 'updated_at', 'review']));
    $res = $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", $base + ['review' => [
        'enabled' => true, 'topics' => ['health' => false], 'timeout_minutes' => 30, 'on_timeout' => 'send',
        'custom' => [['key' => 'mayoristas', 'title' => 'Precios al por mayor', 'description' => 'más de 100 unidades']],
    ]])->assertOk();
    expect($res->json('settings.review.topics'))->toBe(['complaint' => true, 'refund' => true, 'legal' => true, 'health' => false])
        ->and($res->json('settings.review.timeout_minutes'))->toBe(30)->and($res->json('settings.review.on_timeout'))->toBe('send')
        ->and($res->json('settings.review.hold_text'))->toBe('Déjame revisarlo con el equipo y ya te respondo.');
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", $base + ['review' => ['timeout_minutes' => 7]])
        ->assertUnprocessable()->assertJsonValidationErrors('review.timeout_minutes');
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", $base + ['review' => ['custom' => [['key' => 'refund', 'title' => 'Otro']]]])
        ->assertUnprocessable()->assertJsonValidationErrors('review.custom.0.key');
    expect(($this->in)(fn () => AgentSettings::current($this->ws->id)->reviewRules()['timeout_minutes']))->toBe(30);
});
