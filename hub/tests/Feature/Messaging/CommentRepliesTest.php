<?php

use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Comments\CommentReplies;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * 0.32.0, revisión de módulos C12: comentarios de Instagram y Facebook al chat. Quien comenta una palabra de las reglas
 * («PRECIO») recibe el mensaje por privado (Send API con `recipient.comment_id`), y la conversación entra a la bandeja:
 * cuando la persona responde, sigue en el mismo chat, con el agente.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $rules = ['enabled' => true, 'rules' => [
        ['keywords' => ['PRECIO', 'cuánto vale'], 'message' => 'Hola, te escribo por tu comentario. El galón está en promoción, ¿de qué color lo buscas?'],
        ['keywords' => ['envío'], 'message' => 'Enviamos a todo el país.'],
    ]];
    [$this->messenger, $this->instagram] = ($this->in)(fn () => [
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger', 'display_name' => 'Pinturas La 14',
            'status' => 'active', 'is_default' => true, 'external_id' => '5551', 'identity' => 'Pinturas La 14',
            'config' => ['page_id' => '5551', 'page_access_token' => 'EAAP-token-de-la-pagina', 'comment_replies' => $rules]]),
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'instagram', 'provider' => 'meta_instagram', 'display_name' => '@pinturasla14',
            'status' => 'active', 'is_default' => true, 'external_id' => '1784', 'identity' => '@pinturasla14',
            'config' => ['page_id' => '5551', 'ig_user_id' => '1784', 'page_access_token' => 'EAAP-token-de-la-pagina', 'comment_replies' => $rules]]),
    ]);
    $this->graph = [];
    $this->replyResponse = fn () => Http::response(['recipient_id' => '7001', 'message_id' => 'm_PRIV'.count($this->graph)]);
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $this->graph[] = ['method' => $r->method(), 'url' => $r->url(), 'auth' => $r->header('Authorization')[0] ?? null, 'body' => $r->method() === 'POST' ? json_decode($r->body(), true) : null];
        $path = (string) parse_url($r->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/messages') => ($this->replyResponse)(),
            str_ends_with($path, '/subscribed_apps') && $r->method() === 'GET' => Http::response(['data' => []]),
            str_ends_with($path, '/subscribed_apps') => Http::response(['success' => true]),
            default => Http::response(['first_name' => 'Luisa', 'last_name' => 'Gómez']),
        };
    }]);
});

function commentPost($test, array $payload)
{
    $body = json_encode($payload);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

/** Un comentario de la página de Facebook (`feed`). */
function fbComment(string $text, string $comment = '111_222', string $from = '4040', string $post = '5551_900', ?int $at = null): array
{
    return ['object' => 'page', 'entry' => [['id' => '5551', 'time' => now()->getTimestamp(), 'changes' => [['field' => 'feed', 'value' => [
        'item' => 'comment', 'verb' => 'add', 'comment_id' => $comment, 'post_id' => $post, 'parent_id' => $post,
        'message' => $text, 'from' => ['id' => $from, 'name' => 'Luisa Gómez'], 'created_time' => $at ?? now()->getTimestamp(),
    ]]]]]];
}

/** Un comentario de Instagram (`comments`): con inicio de sesión de Facebook el ID va en `comment_id` (0.69.9); `id` es el de antes. */
function igComment(string $text, string $comment = '17890001', string $from = '6060', string $idKey = 'comment_id'): array
{
    return ['object' => 'instagram', 'entry' => [['id' => '1784', 'time' => now()->getTimestamp(), 'changes' => [['field' => 'comments', 'value' => [
        $idKey => $comment, 'text' => $text, 'from' => ['id' => $from, 'username' => 'luisa.g'], 'media' => ['id' => '17950001', 'media_product_type' => 'FEED'],
    ]]]]]];
}

/** @return list<array{method: string, url: string, auth: string|null, body: array<mixed>|null}> */
function privateReplies($test): array
{
    return array_values(array_filter($test->graph, fn (array $g) => $g['method'] === 'POST' && str_ends_with((string) parse_url($g['url'], PHP_URL_PATH), '/messages')));
}

it('compara sin mayúsculas, tildes ni signos y por palabras completas', function () {
    $rules = [['keywords' => ['PRECIO', 'cuánto vale'], 'message' => 'A'], ['keywords' => ['envío'], 'message' => 'B']];

    expect(CommentReplies::match('¡Precio!! 🙏', $rules))->toMatchArray(['rule' => 0, 'keyword' => 'PRECIO'])
        ->and(CommentReplies::match('y cuanto VALE el galón?', $rules))->toMatchArray(['rule' => 0, 'keyword' => 'cuánto vale'])
        ->and(CommentReplies::match('hacen ENVIO a Pasto?', $rules))->toMatchArray(['rule' => 1, 'message' => 'B'])
        ->and(CommentReplies::match('qué preciosa pintura', $rules))->toBeNull()
        ->and(CommentReplies::match('', $rules))->toBeNull()
        ->and(CommentReplies::normalize(['enabled' => true, 'rules' => [['keywords' => ['  ', '¿?', 'Precio', 'precio'], 'message' => 'Hola']]]))
        ->toBe(['enabled' => true, 'rules' => [['keywords' => ['Precio'], 'message' => 'Hola']]])
        ->and(CommentReplies::normalize(['enabled' => true, 'rules' => [['keywords' => ['precio'], 'message' => '  ']]]))->toBe(['enabled' => false, 'rules' => []]);
});

it('responde por privado a quien comenta la palabra en Facebook y el chat entra a la bandeja', function () {
    commentPost($this, fbComment('PRECIO por favor'))->assertOk();

    $sent = privateReplies($this);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['url'])->toContain('/5551/messages')->not->toContain('EAAP')
        ->and($sent[0]['auth'])->toBe('Bearer EAAP-token-de-la-pagina')
        ->and($sent[0]['body'])->toBe(['recipient' => ['comment_id' => '111_222'], 'message' => ['text' => 'Hola, te escribo por tu comentario. El galón está en promoción, ¿de qué color lo buscas?']]);

    [$message, $conversation, $identity, $event] = ($this->in)(fn () => [
        Message::query()->where('source_type', 'comment_reply')->sole(),
        Conversation::query()->where('channel_account_id', $this->messenger->id)->sole(),
        ContactIdentity::query()->where('type', 'messenger_psid')->sole(),
        ConversationEvent::query()->where('kind', 'comment_reply')->sole(),
    ]);
    // El contacto es el PSID que devuelve Meta (recipient_id), no el ID del comentario.
    expect($identity->value)->toBe('5551:7001')
        ->and($message->direction)->toBe('out')->and($message->kind->value)->toBe('service')->and($message->status)->toBe('sent')
        ->and($message->idempotency_key)->toBe('comment:111_222')->and($message->provider_message_id)->toStartWith('m_PRIV') // antes va la lectura de la publicación (0.53.0)
        ->and($message->conversation_id)->toBe($conversation->id)->and($message->contact_id)->toBe($identity->contact_id)
        ->and($message->payload['comment'])->toBe(['id' => '111_222', 'post_id' => '5551_900', 'keyword' => 'PRECIO'])
        ->and($conversation->status)->toBe('open')->and($conversation->window_expires_at)->toBeNull()
        // 0.44.1: el chat nuevo queda arriba en la bandeja (antes `last_message_at` quedaba vacío y se iba al final).
        ->and($conversation->last_message_at?->toIso8601String())->toBe(now()->toIso8601String())
        ->and($event->data)->toBe(['keyword' => 'PRECIO', 'network' => 'facebook'])->and($event->actor)->toBe('contact');

    // En la bandeja: el mensaje con quién lo mandó y la línea de la historia.
    $chat = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$conversation->publicId()}")->assertOk();
    expect(collect($chat->json('messages'))->firstWhere('source', 'comment_reply')['author'])->toBe(['kind' => 'user', 'name' => 'Respuesta automática a un comentario'])
        ->and(collect($chat->json('events'))->firstWhere('kind', 'comment_reply')['data'])->toBe(['keyword' => 'PRECIO', 'network' => 'facebook']);

    // Cuando responde por privado, sigue en el mismo chat y se abre la ventana: lo atiende el agente como cualquier otro.
    commentPost($this, ['object' => 'page', 'entry' => [['id' => '5551', 'time' => now()->getTimestampMs(), 'messaging' => [
        ['sender' => ['id' => '7001'], 'recipient' => ['id' => '5551'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm_IN1', 'text' => 'Azul, ¿cuánto cuesta?']],
    ]]]])->assertOk();
    [$inbound, $after] = ($this->in)(fn () => [Message::query()->where('direction', 'in')->sole(), Conversation::query()->whereKey($conversation->id)->sole()]);
    expect($inbound->conversation_id)->toBe($conversation->id)->and($after->window_expires_at)->not->toBeNull()
        ->and(Conversation::withoutWorkspaceScope()->count())->toBe(1);

    // Las respuestas de los últimos 30 días y cuántos respondieron.
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/channels/{$this->messenger->publicId()}/comment-replies")
        ->assertOk()->assertJsonPath('data.stats', ['days' => 30, 'sent' => 1, 'replied' => 1]);
});

it('responde los comentarios de Instagram por la página vinculada', function () {
    commentPost($this, igComment('cuanto vale?'))->assertOk();

    $sent = privateReplies($this);
    expect($sent)->toHaveCount(1)->and($sent[0]['url'])->toContain('/5551/messages')
        ->and($sent[0]['body']['recipient'])->toBe(['comment_id' => '17890001']);
    [$identity, $event] = ($this->in)(fn () => [ContactIdentity::query()->where('type', 'instagram_igsid')->sole(), ConversationEvent::query()->where('kind', 'comment_reply')->sole()]);
    expect($identity->value)->toBe('1784:7001')->and($event->data)->toBe(['keyword' => 'cuánto vale', 'network' => 'instagram']);

    // El formato de antes (`id`) también se entiende.
    commentPost($this, igComment('PRECIO', '17890002', '6061', 'id'))->assertOk();
    expect(privateReplies($this))->toHaveCount(2)->and(privateReplies($this)[1]['body']['recipient'])->toBe(['comment_id' => '17890002']);
});

it('0.69.9: si Meta no devuelve a quién le escribió, no crea un contacto con el ID de quien comentó', function () {
    Log::spy();
    $this->replyResponse = fn () => Http::response(['message_id' => 'm_PRIV_SIN']);
    commentPost($this, igComment('PRECIO'))->assertOk();

    expect(privateReplies($this))->toHaveCount(1)
        ->and(($this->in)(fn () => ContactIdentity::query()->whereIn('type', ['instagram_igsid', 'messenger_psid'])->count()))->toBe(0)
        ->and(($this->in)(fn () => Conversation::query()->count()))->toBe(0);
    Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $ctx = []) => $m === 'igr.messaging.comment_reply_no_recipient' && $ctx['provider'] === 'meta_instagram')->once();

    // Cuando la persona responde por privado, entra con su IGSID y queda una sola persona.
    commentPost($this, ['object' => 'instagram', 'entry' => [['id' => '1784', 'time' => now()->getTimestampMs(), 'messaging' => [
        ['sender' => ['id' => '7001'], 'recipient' => ['id' => '1784'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'ig_IN1', 'text' => 'Azul']],
    ]]]])->assertOk();
    expect(($this->in)(fn () => ContactIdentity::query()->where('type', 'instagram_igsid')->pluck('value')->all()))->toBe(['1784:7001']);
});

it('no responde sin la palabra, apagado, a la propia página ni a comentarios viejos', function () {
    commentPost($this, fbComment('qué preciosa pintura'))->assertOk();
    commentPost($this, fbComment('PRECIO', '111_300', '5551'))->assertOk(); // la página comentando su publicación
    commentPost($this, fbComment('PRECIO', '111_301', at: now()->subDays(8)->getTimestamp()))->assertOk();
    commentPost($this, ['object' => 'page', 'entry' => [['id' => '5551', 'changes' => [['field' => 'feed', 'value' => [
        'item' => 'comment', 'verb' => 'edited', 'comment_id' => '111_302', 'post_id' => '5551_900', 'message' => 'precio', 'from' => ['id' => '4040'],
    ]]]]]])->assertOk();
    ($this->in)(function () {
        $this->instagram->mergeConfig(['comment_replies' => ['enabled' => false, 'rules' => [['keywords' => ['precio'], 'message' => 'Hola']]]]);
        $this->instagram->save();
    });
    commentPost($this, igComment('PRECIO'))->assertOk();

    expect(privateReplies($this))->toBe([])
        ->and(Message::withoutWorkspaceScope()->count())->toBe(0);
});

it('responde una vez por comentario y una vez por persona y publicación al día', function () {
    commentPost($this, fbComment('precio'))->assertOk();
    commentPost($this, fbComment('precio'))->assertOk(); // Meta repite el aviso
    commentPost($this, fbComment('PRECIO???', '111_223'))->assertOk(); // la misma persona otra vez en la misma publicación
    expect(privateReplies($this))->toHaveCount(1);

    commentPost($this, fbComment('precio', '111_224', post: '5551_901'))->assertOk(); // otra publicación
    commentPost($this, fbComment('envio?', '111_225', '4041'))->assertOk(); // otra persona, la segunda regla
    $sent = privateReplies($this);
    expect($sent)->toHaveCount(3)->and($sent[2]['body']['message']['text'])->toBe('Enviamos a todo el país.');
});

it('guarda la falla de Meta para el dueño y reintenta las temporales', function () {
    Log::spy();
    $this->replyResponse = fn () => Http::response(['error' => ['message' => 'This comment has already been replied to', 'code' => 10900]], 400);
    commentPost($this, fbComment('precio'))->assertOk();

    expect(Message::withoutWorkspaceScope()->count())->toBe(0);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $ctx = []) => $m === 'igr.messaging.comment_reply_failed'
        && $ctx['code'] === '10900' && ! str_contains(json_encode($ctx), 'precio') && ! str_contains(json_encode($ctx), 'EAAP'))->once();
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/channels/{$this->messenger->publicId()}/comment-replies")
        ->assertOk()->assertJsonPath('data.last_error.code', '10900')->assertJsonPath('data.last_error.message', 'This comment has already been replied to');

    // Una falla temporal no gasta el comentario: el siguiente aviso lo responde.
    $this->replyResponse = fn () => Http::response(['error' => ['message' => 'Temporary', 'code' => 2]], 500);
    commentPost($this, fbComment('precio', '111_400', '4050'))->assertOk();
    $this->replyResponse = fn () => Http::response(['recipient_id' => '7002', 'message_id' => 'm_OK']);
    commentPost($this, fbComment('precio', '111_400', '4050'))->assertOk();
    expect(($this->in)(fn () => Message::query()->where('idempotency_key', 'comment:111_400')->value('provider_message_id')))->toBe('m_OK');
    // Al salir una, la falla de antes deja de mostrarse.
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/channels/{$this->messenger->publicId()}/comment-replies")
        ->assertOk()->assertJsonPath('data.last_error', null);
});

/* «Escribirle por privado» (0.84.0): decía «Ya le escribiste…» durante 8 días sin que hubiera salido nada. */

function privateByHand($test, string $comment)
{
    $row = ($test->in)(fn () => SocialComment::query()->where('external_id', $comment)->sole());

    return $test->actingAs($test->owner)->postJson("/api/w/{$test->ws->publicId()}/inbox/comments/{$row->publicId()}/private", ['text' => 'Hola, te cuento por aquí.']);
}

it('si la respuesta automática no salió, el equipo sí puede escribirle, y una sola vez', function () {
    $ok = $this->replyResponse;
    $this->replyResponse = fn () => Http::response(['error' => ['message' => 'Error validating access token', 'code' => 190]], 401);
    commentPost($this, fbComment('precio'))->assertOk();
    expect(($this->in)(fn () => Message::query()->count()))->toBe(0);

    $this->replyResponse = $ok;
    $before = count(privateReplies($this));
    privateByHand($this, '111_222')->assertOk();
    expect(count(privateReplies($this)))->toBe($before + 1)
        ->and(($this->in)(fn () => Message::query()->sole()->payload['text']))->toBe('Hola, te cuento por aquí.');
    privateByHand($this, '111_222')->assertStatus(422)->assertJsonPath('reason', 'already');
    commentPost($this, fbComment('precio'))->assertOk(); // Meta repite el aviso
    expect(count(privateReplies($this)))->toBe($before + 1);
});

it('si comentó dos veces, la automática sale una vez y el equipo puede escribirle por la otra', function () {
    commentPost($this, fbComment('precio'))->assertOk();
    commentPost($this, fbComment('¿y el precio del galón?', '111_223'))->assertOk();
    expect(privateReplies($this))->toHaveCount(1);

    privateByHand($this, '111_223')->assertOk();
    privateByHand($this, '111_222')->assertStatus(422)->assertJsonPath('reason', 'already');
    expect(array_map(fn (array $g) => $g['body']['recipient']['comment_id'], privateReplies($this)))->toBe(['111_222', '111_223']);
});

it('una marca sin mensaje deja de bloquear a los dos minutos; mientras otro lo envía, no sale dos veces', function () {
    commentPost($this, fbComment('buenas'))->assertOk(); // sin palabra clave: nada automático
    $key = "ws:{$this->ws->id}:cmtreply:111_222";
    Cache::put($key, now()->getTimestamp(), 600); // otro proceso lo está enviando ahora
    privateByHand($this, '111_222')->assertStatus(422)->assertJsonPath('reason', 'already');
    Cache::put($key, 1, 600); // la que dejaban las versiones anteriores
    privateByHand($this, '111_222')->assertOk();
    expect(privateReplies($this))->toHaveCount(1);
});

it('guarda las reglas, suscribe la página a los comentarios y audita sin los textos', function () {
    ($this->in)(function () {
        $this->messenger->mergeConfig(['comment_replies' => null]);
        $this->messenger->save();
    });
    $api = "/api/w/{$this->ws->publicId()}/channels/{$this->messenger->publicId()}/comment-replies";
    $this->actingAs($this->owner)->getJson($api)->assertOk()
        ->assertJsonPath('data.enabled', false)->assertJsonPath('data.rules', [])->assertJsonPath('data.network', 'facebook')
        ->assertJsonPath('data.limits.rules', 5)->assertJsonPath('data.limits.message', 900);

    $this->actingAs($this->owner)->putJson($api, ['enabled' => true, 'rules' => [['keywords' => ['¿?', ''], 'message' => 'Hola']]])
        ->assertUnprocessable()->assertJsonValidationErrors('rules');
    $this->actingAs($this->owner)->putJson($api, ['enabled' => true, 'rules' => [['keywords' => ['precio'], 'message' => str_repeat('a', 901)]]])
        ->assertUnprocessable()->assertJsonValidationErrors('rules.0.message');
    expect($this->graph)->toBe([]);

    $this->actingAs($this->owner)->putJson($api, ['enabled' => true, 'rules' => [['keywords' => ['Precio', 'precio', 'INFO'], 'message' => 'Hola, ¿qué te interesa?']]])
        ->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.rules', [['keywords' => ['Precio', 'INFO'], 'message' => 'Hola, ¿qué te interesa?']])
        ->assertJsonPath('data.subscription_error', null);
    $subscribe = collect($this->graph)->first(fn (array $g) => $g['method'] === 'POST' && str_contains($g['url'], '/5551/subscribed_apps'));
    expect($subscribe['body']['subscribed_fields'])->toContain('feed')->toContain('messages')->and($subscribe['url'])->not->toContain('EAAP');

    $log = DB::table('audit_logs')->where('action', 'channel.comment_replies_saved')->first();
    expect($log)->not->toBeNull()->and((string) $log->changes)->not->toContain('Precio')->not->toContain('te interesa')->toContain('keywords');

    // Instagram no toca la suscripción de la página; apagar no la cambia.
    $this->graph = [];
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/channels/{$this->instagram->publicId()}/comment-replies", ['enabled' => false, 'rules' => []])
        ->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.network', 'instagram');
    expect($this->graph)->toBe([]);
});

it('solo para Messenger e Instagram y solo quien administra el espacio de trabajo', function () {
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/channels/{$this->wa->publicId()}/comment-replies")
        ->assertUnprocessable()->assertJsonValidationErrors('account');
    $api = "/api/w/{$this->ws->publicId()}/channels/{$this->messenger->publicId()}/comment-replies";
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->getJson($api)->assertForbidden();
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->putJson($api, ['enabled' => false, 'rules' => []])->assertForbidden();
});
