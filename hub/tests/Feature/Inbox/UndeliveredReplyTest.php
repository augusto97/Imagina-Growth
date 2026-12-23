<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Actions\ResolveStuckMessages;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Una respuesta que no salió (0.84.0, auditoría C4). Antes el chat quedaba como respondido: la lista decía «Tú: Vale 90 mil», nadie
 * se enteraba, el motivo iba en inglés y no había cómo volver a enviarla.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    // Meta: lo que responde a cada envío, en orden (el último se repite). `null` = lo recibe.
    $this->meta = [null];
    $this->sent = [];
    Http::fake(['graph.test/*' => function (HttpRequest $request) {
        $body = json_decode($request->body(), true);
        if (! isset($body['to'])) {
            return Http::response(['success' => true]); // «escribiendo…» y «visto»
        }
        $this->sent[] = $body;
        $answer = $this->meta[min(count($this->sent), count($this->meta)) - 1];

        return $answer === null ? Http::response(['messages' => [['id' => 'wamid.OUT'.count($this->sent)]]])
            : Http::response(['error' => ['message' => "(#{$answer}) Message undeliverable", 'code' => $answer, 'error_data' => ['details' => 'Message Undeliverable.']]], 400);
    }]);
    undeliveredSays($this, '¿Cuánto vale el galón?');
    $this->waiting = undeliveredChat($this)->awaiting_since;
    $this->travel(4)->minutes();
});

function undeliveredWebhook($test, array $value): void
{
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111']] + $value]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
}

function undeliveredSays($test, string $text): void
{
    undeliveredWebhook($test, ['contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Laura']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]]]);
}

/** Meta lo recibió y después avisa que no pudo entregarlo. */
function undeliveredLater($test, string $providerId, int $code): void
{
    undeliveredWebhook($test, ['statuses' => [['id' => $providerId, 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '573001234567',
        'errors' => [['code' => $code, 'title' => 'Message undeliverable', 'error_data' => ['details' => 'Message Undeliverable.']]]]]]);
}

function undeliveredChat($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->firstOrFail());
}

function undeliveredWrite($test, string $text = 'Vale 90 mil', array $more = [])
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/conversations/".undeliveredChat($test)->publicId().'/messages', ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => $text, ...$more]);
}

/** @return list<Message> */
function undeliveredOut($test): array
{
    return ($test->in)(fn () => Message::query()->where('direction', 'out')->orderBy('id')->get()->all());
}

/** @return list<array{user: string, title: string, body: string|null}> */
function undeliveredNotices($test): array
{
    return ($test->in)(fn () => Notice::query()->where('kind', 'conversation.undelivered')->orderBy('id')->get()
        ->map(fn (Notice $n) => ['user' => $n->user_id, 'title' => $n->title, 'body' => $n->body])->all());
}

function undeliveredRow($test): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/conversations")->assertOk()->json('data.0');
}

/** @return list<array<string, mixed>> los mensajes del chat como los ve la pantalla */
function undeliveredSeen($test): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/conversations/".undeliveredChat($test)->publicId())->assertOk()->json('messages');
}

function undeliveredRetry($test, Message $message)
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/conversations/".undeliveredChat($test)->publicId()."/messages/{$message->publicId()}/retry");
}

it('si Meta rechaza la respuesta, el chat sigue esperando, la fila lo dice y quien la escribió se entera', function () {
    $this->meta = [131026];

    undeliveredWrite($this)->assertCreated();

    $c = undeliveredChat($this);
    expect($c->awaiting_since?->toIso8601String())->toBe($this->waiting->toIso8601String());

    $row = undeliveredRow($this);
    expect($row['awaiting_since'])->toBe($this->waiting->toIso8601String())
        ->and($row['preview']['text'])->toBe('Vale 90 mil')
        ->and($row['preview']['undelivered'])->toContain('WhatsApp no pudo entregarlo');

    $problem = collect(undeliveredSeen($this))->last()['problem'];
    expect($problem['text'])->toContain('WhatsApp no pudo entregarlo')->not->toContain('undeliverable')
        ->and($problem['detail'])->toContain('131026')
        ->and($problem['retry'])->toBeTrue();

    expect(undeliveredNotices($this))->toHaveCount(1)
        ->and(undeliveredNotices($this)[0]['user'])->toBe($this->owner->id)
        ->and(undeliveredNotices($this)[0]['title'])->toBe('No salió tu respuesta a Ana')
        ->and(undeliveredNotices($this)[0]['body'])->toContain('WhatsApp no pudo entregarlo');
});

it('si Meta lo avisa después, también', function () {
    undeliveredWrite($this)->assertCreated();
    expect(undeliveredChat($this)->awaiting_since)->toBeNull();
    $this->travel(20)->seconds();

    undeliveredLater($this, 'wamid.OUT1', 131026);
    undeliveredLater($this, 'wamid.OUT1', 131026);

    expect(undeliveredChat($this)->awaiting_since?->toIso8601String())->toBe($this->waiting->toIso8601String())
        ->and(undeliveredNotices($this))->toHaveCount(1);
});

it('si después salió otra respuesta, el chat sigue respondido y no se avisa', function () {
    undeliveredWrite($this)->assertCreated();
    $this->travel(2)->seconds();
    undeliveredWrite($this, '¿Te lo aparto?')->assertCreated();

    undeliveredLater($this, 'wamid.OUT1', 131053);

    expect(undeliveredChat($this)->awaiting_since)->toBeNull()
        ->and(undeliveredNotices($this))->toBe([])
        ->and(undeliveredRow($this)['preview']['undelivered'])->toBeNull()
        // La burbuja sí lo dice.
        ->and(collect(undeliveredSeen($this))->firstWhere('text', 'Vale 90 mil')['problem']['text'])->toContain('archivo');
});

it('varios seguidos que no salen devuelven la espera de antes del primero y avisan una sola vez', function () {
    $this->meta = [131026];
    undeliveredWrite($this)->assertCreated();
    $this->travel(5)->seconds();
    undeliveredWrite($this, '¿Te lo aparto?')->assertCreated();

    expect(undeliveredChat($this)->awaiting_since?->toIso8601String())->toBe($this->waiting->toIso8601String())
        ->and(undeliveredNotices($this))->toHaveCount(1);
});

it('el cliente volvió a escribir antes de que fallara: la espera es la de antes', function () {
    undeliveredWrite($this)->assertCreated();
    $this->travel(1)->minutes();
    undeliveredSays($this, '¿Hola?');
    $this->travel(1)->minutes();

    undeliveredLater($this, 'wamid.OUT1', 131026);

    expect(undeliveredChat($this)->awaiting_since?->toIso8601String())->toBe($this->waiting->toIso8601String());
});

it('en un chat que ya se cerró avisa, pero no lo pone a esperar', function () {
    undeliveredWrite($this)->assertCreated();
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/".undeliveredChat($this)->publicId(), ['status' => 'closed'])->assertOk();

    undeliveredLater($this, 'wamid.OUT1', 131026);

    expect(undeliveredChat($this))->status->toBe('closed')->awaiting_since->toBeNull()
        ->and(undeliveredNotices($this))->toHaveCount(1);
});

it('si el negocio escribió primero no hay nadie esperando, pero igual se avisa', function () {
    undeliveredWrite($this)->assertCreated();
    $this->travel(1)->hours();
    undeliveredWrite($this, 'Ya llegó el color que buscabas')->assertCreated();

    undeliveredLater($this, 'wamid.OUT2', 131026);

    expect(undeliveredChat($this)->awaiting_since)->toBeNull()
        ->and(undeliveredNotices($this))->toHaveCount(1);
});

it('si no salió la de la IA, avisa a quien tiene el chat y el cliente sigue esperando', function () {
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Vendemos pinturas.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'learning' => ['mode' => 'off', 'memory' => false]]));
    ($this->in)(fn () => Conversation::query()->firstOrFail()->forceFill(['ai_mode' => 'auto', 'assignee_id' => $this->owner->id])->save());
    $this->meta = [131026];
    FakeAiGateway::install()->reply('¡Hola! Con gusto te cuento del galón. ¿De qué color lo buscas?');
    $in = ($this->in)(fn () => Message::query()->where('direction', 'in')->firstOrFail());

    ($this->in)(fn () => (new RunConversationAgent($this->ws->id, undeliveredChat($this)->id, $in->id))->handle(app(ConversationAgent::class)));

    expect(undeliveredOut($this))->toHaveCount(1)
        ->and(undeliveredOut($this)[0]->status)->toBe('failed')
        ->and(undeliveredChat($this)->awaiting_since?->toIso8601String())->toBe($this->waiting->toIso8601String())
        ->and(undeliveredNotices($this))->toHaveCount(1)
        ->and(undeliveredNotices($this)[0]['title'])->toBe('No salió la respuesta de la IA a Ana');
});

it('el cierre por inactividad no le escribe ni lo cierra', function () {
    $settings = (array) ($this->ws->fresh()->settings ?? []);
    $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['service' => ServiceLevel::normalize(['idle' => ['enabled' => true]])]);
    $this->ws->forceFill(['settings' => $settings])->save();
    $this->meta = [131026, null];
    undeliveredWrite($this)->assertCreated();

    foreach (['2026-11-19 11:00:00', '2026-11-20 11:00:00'] as $at) {
        $this->travelTo(CarbonImmutable::parse($at, 'America/Bogota'));
        $this->artisan('igr:inbox:idle')->assertSuccessful();
    }

    expect(undeliveredChat($this)->status)->toBe('open')->and(undeliveredOut($this))->toHaveCount(1);
});

it('uno que se quedó enviándose y no salió, también', function () {
    Queue::fake([SendMessageJob::class]);
    undeliveredWrite($this)->assertCreated();
    ($this->in)(fn () => Message::query()->where('direction', 'out')->update(['status' => 'sending', 'updated_at' => now()]));

    foreach ([20, 40] as $minutes) {
        $this->travel(20)->minutes();
        app(ResolveStuckMessages::class)->handle();
        ($this->in)(fn () => Message::query()->where('direction', 'out')->where('status', 'queued')->update(['status' => 'sending']));
    }

    expect(undeliveredOut($this)[0]->status)->toBe('failed')
        ->and(undeliveredChat($this)->awaiting_since?->toIso8601String())->toBe($this->waiting->toIso8601String())
        ->and(undeliveredNotices($this))->toHaveCount(1);
});

it('una respuesta automática que no sale no avisa ni mueve la espera', function () {
    ($this->in)(function () {
        $c = Conversation::query()->firstOrFail();
        $m = new Message;
        $m->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'conversation_id' => $c->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'provider_message_id' => 'wamid.AUTO', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'source_id' => $c->id, 'idempotency_key' => 'auto:welcome:x', 'status' => 'sent',
            'payload' => ['text' => '¡Hola! Ya te atendemos.']])->save();
        ConversationEvent::record($this->ws->id, $c->id, 'message', 'auto', ['message' => $m->publicId(), 'type' => 'text']);
    });

    undeliveredLater($this, 'wamid.AUTO', 131026);

    expect(undeliveredNotices($this))->toBe([])
        ->and(undeliveredChat($this)->awaiting_since?->toIso8601String())->toBe($this->waiting->toIso8601String())
        ->and(collect(undeliveredSeen($this))->firstWhere('text', '¡Hola! Ya te atendemos.')['problem']['retry'])->toBeFalse();
});

it('la fila solo marca lo que alguien esperaba que saliera: no una campaña cancelada ni lo que la IA dejó porque el equipo se encargó', function () {
    $c = undeliveredChat($this);
    $row = function (array $over, ?string $actor = null) use ($c): ?string {
        ($this->in)(function () use ($c, $over, $actor) {
            Message::query()->where('conversation_id', $c->id)->where('direction', 'out')->delete();
            $m = Message::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $c->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp',
                'provider' => 'meta_cloud', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'payload' => ['type' => 'text', 'text' => 'Hola'], ...$over]);
            if ($actor !== null) {
                ConversationEvent::record($this->ws->id, $c->id, 'message', $actor, ['message' => $m->publicId(), 'type' => 'text']);
            }
        });

        return undeliveredRow($this)['preview']['undelivered'];
    };

    expect($row(['source_type' => 'campaign', 'status' => 'skipped', 'failed_reason' => 'La campaña se canceló']))->toBeNull()
        ->and($row(['source_type' => 'campaign', 'status' => 'failed', 'error_code' => '131026']))->toContain('WhatsApp no pudo entregarlo')
        ->and($row(['status' => 'skipped', 'policy_reason' => 'team_first'], 'ai'))->toBeNull()
        ->and($row(['status' => 'denied', 'policy_reason' => 'outside_24h_window'], $this->owner->id))->toBeString();
});

it('«Volver a enviar» manda el mismo mensaje una sola vez, aunque se toque dos veces', function () {
    $this->meta = [131026, null];
    undeliveredWrite($this)->assertCreated();
    $message = undeliveredOut($this)[0];
    $this->travel(3)->minutes();

    undeliveredRetry($this, $message)->assertCreated()->assertJsonPath('message_id', $message->publicId());
    undeliveredRetry($this, $message)->assertOk();

    expect($this->sent)->toHaveCount(2)
        ->and($this->sent[1]['text']['body'])->toBe('Vale 90 mil')
        ->and(undeliveredOut($this))->toHaveCount(1)
        ->and(undeliveredOut($this)[0])->status->toBe('sent')->failed_reason->toBeNull()
        ->and(undeliveredChat($this))->awaiting_since->toBeNull()
        ->and(undeliveredRow($this)['preview']['undelivered'])->toBeNull()
        ->and(collect(undeliveredSeen($this))->last())->toMatchArray(['id' => $message->publicId(), 'status' => 'sent', 'problem' => null]);
});

it('dos toques a la vez encolan un solo envío', function () {
    $this->meta = [131026, null];
    undeliveredWrite($this)->assertCreated();
    $message = undeliveredOut($this)[0];
    Queue::fake([SendMessageJob::class]);

    undeliveredRetry($this, $message)->assertCreated();
    undeliveredRetry($this, $message)->assertOk();

    Queue::assertPushed(SendMessageJob::class, 1);
});

it('si vuelve a fallar, el chat vuelve a esperar y se avisa otra vez', function () {
    $this->meta = [131026];
    undeliveredWrite($this)->assertCreated();
    $this->travel(3)->minutes();

    undeliveredRetry($this, undeliveredOut($this)[0])->assertCreated();

    expect(undeliveredChat($this)->awaiting_since?->toIso8601String())->toBe($this->waiting->toIso8601String())
        ->and(undeliveredNotices($this))->toHaveCount(2);
});

it('«Volver a enviar» baja el mensaje al final del chat, después de lo que escribió el cliente', function () {
    $this->meta = [131026, null];
    undeliveredWrite($this)->assertCreated();
    $this->travel(1)->minutes();
    undeliveredSays($this, '¿Hola?');
    $this->travel(1)->minutes();

    undeliveredRetry($this, undeliveredOut($this)[0])->assertCreated();

    expect(array_column(undeliveredSeen($this), 'text'))->toBe(['¿Cuánto vale el galón?', '¿Hola?', 'Vale 90 mil']);
});

it('usa el número corregido de la persona', function () {
    $this->meta = [131026, null];
    undeliveredWrite($this)->assertCreated();
    ($this->in)(fn () => Contact::query()->findOrFail($this->contact->id)->forceFill(['phone' => '+573009998877'])->save());

    undeliveredRetry($this, undeliveredOut($this)[0])->assertCreated();

    expect($this->sent[1]['to'])->toBe('573009998877');
});

it('con las 24 horas cerradas no sale: dice por qué y ofrece una plantilla', function () {
    $this->meta = [131026, null];
    undeliveredWrite($this)->assertCreated();
    $this->travel(25)->hours();

    undeliveredRetry($this, undeliveredOut($this)[0])->assertStatus(422)->assertJsonPath('message', 'Pasaron más de 24 horas desde el último mensaje del cliente: solo puedes enviar una plantilla aprobada.');

    expect($this->sent)->toHaveCount(1)
        ->and(undeliveredOut($this)[0]->status)->toBe('failed')
        ->and(collect(undeliveredSeen($this))->last()['problem'])->toMatchArray(['retry' => false, 'fix' => 'template']);
});

it('un archivo sale con un enlace nuevo, y si ya no está lo dice', function () {
    Storage::fake('local');
    config(['app.url' => 'https://growth.test']);
    url()->forceScheme('https');
    $this->meta = [131053, null];
    undeliveredWrite($this)->assertCreated();
    $message = undeliveredOut($this)[0];
    $path = 'inbox/'.$this->ws->id.'/out/2026/11/abc123.pdf';
    ($this->in)(function () use ($message, $path) {
        $message->forceFill(['payload' => ['media' => ['type' => 'document', 'url' => 'https://viejo.test/vencido', 'filename' => 'lista.pdf']] + (array) $message->payload])->save();
        MessageAttachment::query()->create(['workspace_id' => $this->ws->id, 'message_id' => $message->id, 'kind' => 'document', 'mime' => 'application/pdf', 'size' => 10, 'disk_path' => $path, 'created_at' => now()]);
    });

    undeliveredRetry($this, $message)->assertCreated();

    expect($this->sent[1]['document']['link'])->toStartWith('https://')->not->toContain('viejo.test')
        ->and($this->sent[1]['document']['filename'])->toBe('lista.pdf');

    ($this->in)(function () use ($message) {
        Message::query()->whereKey($message->id)->update(['status' => 'failed']);
        MessageAttachment::query()->update(['disk_path' => null]);
    });
    undeliveredRetry($this, $message)->assertStatus(422)->assertJsonPath('message', 'El archivo ya no está: vuelve a adjuntarlo.');
});

it('volver a enviar lo de la IA sale aunque alguien ya se encargara, y no apaga la IA', function () {
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Vendemos pinturas.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'learning' => ['mode' => 'off', 'memory' => false]]));
    ($this->in)(fn () => Conversation::query()->firstOrFail()->forceFill(['ai_mode' => 'auto'])->save());
    $this->meta = [131026, null];
    FakeAiGateway::install()->reply('¡Hola! Con gusto te cuento del galón. ¿De qué color lo buscas?');
    $in = ($this->in)(fn () => Message::query()->where('direction', 'in')->firstOrFail());
    ($this->in)(fn () => (new RunConversationAgent($this->ws->id, undeliveredChat($this)->id, $in->id))->handle(app(ConversationAgent::class)));
    $message = undeliveredOut($this)[0];

    undeliveredRetry($this, $message)->assertCreated();

    expect(undeliveredOut($this)[0]->status)->toBe('sent')->and(undeliveredChat($this)->ai_mode)->toBe('auto');

    // Y si mientras tanto alguien la apagó, también: lo pidió una persona.
    ($this->in)(fn () => Message::query()->whereKey($message->id)->update(['status' => 'failed']));
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/".undeliveredChat($this)->publicId(), ['ai_mode' => 'off'])->assertOk();
    undeliveredRetry($this, $message)->assertCreated();
    expect(undeliveredOut($this)[0]->status)->toBe('sent')->and($this->sent)->toHaveCount(3);
});

it('la IA no cuenta como dicho lo que el cliente no recibió', function () {
    $this->meta = [131026, null];
    undeliveredWrite($this, 'Vale 90 mil y te lo llevo hoy')->assertCreated();
    $this->travel(2)->minutes();
    undeliveredSays($this, '¿Me puedes decir el precio?');
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Vendemos pinturas.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'learning' => ['mode' => 'off', 'memory' => false]]));
    ($this->in)(fn () => Conversation::query()->firstOrFail()->forceFill(['ai_mode' => 'auto', 'ai_hold' => null])->save());
    $ai = FakeAiGateway::install()->reply('¡Claro! ¿De qué color lo buscas?');
    $in = ($this->in)(fn () => Message::query()->where('direction', 'in')->orderByDesc('id')->firstOrFail());

    ($this->in)(fn () => (new RunConversationAgent($this->ws->id, undeliveredChat($this)->id, $in->id))->handle(app(ConversationAgent::class)));

    expect(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('¿Me puedes decir el precio?')->not->toContain('Vale 90 mil');
});
