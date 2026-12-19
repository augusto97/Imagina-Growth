<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Support\IceBreakers;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * 0.53.0 «Comentarios» (modulos.md M11): los comentarios de Instagram y Facebook en un solo lugar, contestarlos en público,
 * ocultarlos, escribir por privado a quien comentó, el borrador de la IA, las preguntas sugeridas de Messenger e Instagram y
 * el evento `social.inbound` (contrato v14) para las automatizaciones.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    [$this->messenger, $this->instagram] = ($this->in)(fn () => [
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger', 'display_name' => 'Pinturas La 14',
            'status' => 'active', 'is_default' => true, 'external_id' => '5551', 'identity' => 'Pinturas La 14',
            'config' => ['page_id' => '5551', 'page_access_token' => 'EAAP-token-de-la-pagina']]),
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'instagram', 'provider' => 'meta_instagram', 'display_name' => '@pinturasla14',
            'status' => 'active', 'is_default' => true, 'external_id' => '1784', 'identity' => '@pinturasla14',
            'config' => ['page_id' => '5551', 'ig_user_id' => '1784', 'page_access_token' => 'EAAP-token-de-la-pagina']]),
    ]);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->graph = [];
    $this->graphError = null;
    // El formato nuevo, que es el que responde Meta cuando las preguntas se guardaron así (0.69.9).
    $this->iceBreakers = ['data' => [['call_to_actions' => [
        ['question' => '¿Hacen envíos?', 'payload' => 'igr_ib_1'], ['question' => '¿Qué horario tienen?', 'payload' => 'igr_ib_2'],
    ], 'locale' => 'default']]];
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $body = $r->method() === 'GET' ? null : $r->data();
        $this->graph[] = ['method' => $r->method(), 'path' => $path, 'query' => $query, 'auth' => $r->header('Authorization')[0] ?? null, 'body' => $body];
        if ($this->graphError !== null) {
            return Http::response(['error' => $this->graphError], 400);
        }

        return match (true) {
            str_ends_with($path, '/messages') => Http::response(['recipient_id' => '7001', 'message_id' => 'm_PRIV'.count($this->graph)]),
            str_ends_with($path, '/subscribed_apps') && $r->method() === 'GET' => Http::response(['data' => []]),
            str_ends_with($path, '/subscribed_apps') => Http::response(['success' => true]),
            str_ends_with($path, '/messenger_profile') && $r->method() === 'GET' => Http::response($this->iceBreakers),
            str_ends_with($path, '/messenger_profile') => Http::response(['result' => 'success']),
            str_ends_with($path, '/comments') || str_ends_with($path, '/replies') => Http::response(['id' => 'R'.count($this->graph)]),
            str_ends_with($path, '/5551_900') => Http::response(['permalink_url' => 'https://facebook.com/p/900', 'message' => 'Nuevo color terracota', 'full_picture' => 'https://cdn.test/900.jpg']),
            str_ends_with($path, '/17950001') => Http::response(['permalink' => 'https://instagram.com/p/abc', 'caption' => 'Galón en promo', 'media_type' => 'IMAGE', 'media_url' => 'https://cdn.test/ig.jpg']),
            $r->method() === 'POST' => Http::response(['success' => true]),
            default => Http::response(['first_name' => 'Luisa', 'last_name' => 'Gómez']),
        };
    }]);
});

function cmtPost($test, array $payload)
{
    $body = json_encode($payload);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

/** Un cambio de la página (`feed`): un comentario nuevo, editado, borrado u ocultado. */
function cmtFb(array $value, string $owner = '5551'): array
{
    return ['object' => 'page', 'entry' => [['id' => $owner, 'time' => now()->getTimestamp(), 'changes' => [['field' => 'feed', 'value' => $value + [
        'item' => 'comment', 'verb' => 'add', 'comment_id' => '111_222', 'post_id' => '5551_900', 'parent_id' => '5551_900',
        'message' => '¿Tienen el terracota en galón?', 'from' => ['id' => '4040', 'name' => 'Luisa Gómez'], 'created_time' => now()->getTimestamp(),
    ]]]]]];
}

/** Un comentario de Instagram (`comments`). */
function cmtIg(array $value = []): array
{
    return ['object' => 'instagram', 'entry' => [['id' => '1784', 'time' => now()->getTimestamp(), 'changes' => [['field' => 'comments', 'value' => $value + [
        'id' => '17890001', 'text' => 'Me encanta 😍', 'from' => ['id' => '6060', 'username' => 'luisa.g'], 'media' => ['id' => '17950001', 'media_product_type' => 'FEED'],
    ]]]]]];
}

/** Un comentario guardado a mano para las pruebas de la API. */
function cmtRow($test, array $attributes = []): SocialComment
{
    static $n = 0;
    $n++;

    return ($test->in)(fn () => SocialComment::query()->create($attributes + [
        'workspace_id' => $test->ws->id, 'channel_account_id' => $test->messenger->id, 'network' => 'facebook',
        'external_id' => '900_'.$n, 'post_id' => '5551_900', 'author_id' => (string) (4000 + $n), 'author_name' => 'Persona '.$n,
        'body' => 'Comentario '.$n, 'status' => SocialComment::OPEN, 'hidden' => false, 'commented_at' => now()->subMinutes($n),
    ]));
}

/** @return list<array<string, mixed>> */
function cmtCalls($test, string $method, string $suffix): array
{
    return array_values(array_filter($test->graph, fn (array $g) => $g['method'] === $method && str_ends_with($g['path'], $suffix)));
}

it('guarda los comentarios de Facebook: nuevo, repetido, editado, oculto, borrado y contestado desde la página', function () {
    cmtPost($this, cmtFb([]))->assertOk();
    cmtPost($this, cmtFb([]))->assertOk(); // Meta repite el webhook: no se duplica

    $comment = ($this->in)(fn () => SocialComment::query()->sole());
    expect($comment->network)->toBe('facebook')->and($comment->channel_account_id)->toBe($this->messenger->id)
        ->and($comment->body)->toBe('¿Tienen el terracota en galón?')->and($comment->author_name)->toBe('Luisa Gómez')
        ->and($comment->status)->toBe(SocialComment::OPEN)->and($comment->parent_external_id)->toBeNull()
        // La publicación se lee una sola vez y queda junto al comentario.
        ->and($comment->post)->toBe(['url' => 'https://facebook.com/p/900', 'text' => 'Nuevo color terracota', 'image' => 'https://cdn.test/900.jpg'])
        ->and(cmtCalls($this, 'GET', '/5551_900'))->toHaveCount(1);
    // El nombre y el texto van cifrados en la base.
    $raw = DB::table('social_comments')->where('id', $comment->id)->first();
    expect((string) $raw->body)->not->toContain('terracota')->and((string) $raw->author_name)->not->toContain('Luisa');

    cmtPost($this, cmtFb(['verb' => 'edited', 'message' => '¿Y en cuarto de galón?']))->assertOk();
    cmtPost($this, cmtFb(['verb' => 'hide']))->assertOk();
    expect($comment->refresh()->body)->toBe('¿Y en cuarto de galón?')->and($comment->hidden)->toBeTrue();
    cmtPost($this, cmtFb(['verb' => 'unhide']))->assertOk();
    expect($comment->refresh()->hidden)->toBeFalse();

    // La página contesta desde Facebook: queda contestado y listo.
    cmtPost($this, cmtFb(['comment_id' => '111_333', 'parent_id' => '111_222', 'message' => 'Sí, en galón y cuarto', 'from' => ['id' => '5551', 'name' => 'Pinturas La 14']]))->assertOk();
    $comment->refresh();
    expect($comment->status)->toBe(SocialComment::DONE)->and($comment->reply_body)->toBe('Sí, en galón y cuarto')->and($comment->replied_by)->toBeNull()
        ->and(($this->in)(fn () => SocialComment::query()->count()))->toBe(1); // la respuesta de la página no es un comentario por atender

    // Un comentario con solo una foto se guarda sin texto; un borrado queda marcado.
    $photo = cmtFb(['comment_id' => '111_444']);
    unset($photo['entry'][0]['changes'][0]['value']['message']);
    cmtPost($this, $photo)->assertOk();
    cmtPost($this, cmtFb(['verb' => 'remove', 'comment_id' => '111_444']))->assertOk();
    $only = ($this->in)(fn () => SocialComment::query()->where('external_id', '111_444')->sole());
    expect($only->body)->toBeNull()->and($only->status)->toBe(SocialComment::REMOVED);
});

it('guarda los de Instagram, una respuesta a otro comentario y no los de una cuenta que no está conectada', function () {
    cmtPost($this, cmtIg())->assertOk();
    cmtPost($this, cmtIg(['id' => '17890002', 'text' => '@luisa.g mira', 'parent_id' => '17890001', 'from' => ['id' => '6061', 'username' => 'ana.r']]))->assertOk();
    cmtPost($this, cmtFb(['comment_id' => '9_9'], owner: '999999'))->assertOk();

    $rows = ($this->in)(fn () => SocialComment::query()->orderBy('external_id')->get());
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->network)->toBe('instagram')->and($rows[0]->author_name)->toBe('luisa.g')
        ->and($rows[0]->post)->toBe(['url' => 'https://instagram.com/p/abc', 'text' => 'Galón en promo', 'image' => 'https://cdn.test/ig.jpg'])
        ->and($rows[1]->parent_external_id)->toBe('17890001')
        ->and(cmtCalls($this, 'GET', '/17950001'))->toHaveCount(1); // la misma publicación no se vuelve a leer
});

it('lista por estado, red y cuenta, de a 30 con cursor, y cuenta los pendientes', function () {
    foreach (range(1, 32) as $i) {
        cmtRow($this);
    }
    $done = cmtRow($this, ['status' => SocialComment::DONE]);
    $hidden = cmtRow($this, ['hidden' => true]);
    $ig = cmtRow($this, ['channel_account_id' => $this->instagram->id, 'network' => 'instagram']);

    $first = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments")->assertOk();
    expect($first->json('data'))->toHaveCount(30)
        ->and($first->json('meta.status'))->toBe('open')
        ->and($first->json('meta.open'))->toBe(['facebook' => 32, 'instagram' => 1])
        ->and($first->json('meta.private_days'))->toBe(7)
        ->and(collect($first->json('meta.accounts'))->pluck('network')->sort()->values()->all())->toBe(['facebook', 'instagram'])
        ->and($first->json('data.0'))->toHaveKeys(['id', 'network', 'account', 'author', 'body', 'post', 'reply', 'private', 'can_private']);
    $next = $first->json('meta.next');
    $second = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments?before={$next}")->assertOk();
    expect($second->json('data'))->toHaveCount(3)->and($second->json('meta.next'))->toBeNull()
        ->and(array_intersect(collect($first->json('data'))->pluck('id')->all(), collect($second->json('data'))->pluck('id')->all()))->toBe([]);

    expect(collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments?status=done")->json('data'))->pluck('id')->all())->toBe([$done->publicId()])
        ->and(collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments?status=hidden")->json('data'))->pluck('id')->all())->toBe([$hidden->publicId()])
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments?status=all")->json('data'))->toHaveCount(30)
        ->and(collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments?network=instagram")->json('data'))->pluck('id')->all())->toBe([$ig->publicId()])
        ->and(collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments?account={$this->instagram->publicId()}")->json('data'))->pluck('id')->all())->toBe([$ig->publicId()]);

    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments?status=raro")->assertUnprocessable();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->getJson("{$this->api}/inbox/comments")->assertForbidden();
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->getJson("{$this->api}/inbox/comments")->assertOk();
});

it('contesta en público por la red de cada comentario y lo deja listo, con el token fuera de la URL', function () {
    $fb = cmtRow($this, ['external_id' => '111_222']);
    $ig = cmtRow($this, ['external_id' => '17890001', 'channel_account_id' => $this->instagram->id, 'network' => 'instagram']);

    $row = $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$fb->publicId()}/reply", ['text' => '  Sí, lo tenemos en galón  '])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$ig->publicId()}/reply", ['text' => '¡Gracias!'])->assertOk();

    $fbCall = cmtCalls($this, 'POST', '/111_222/comments')[0];
    $igCall = cmtCalls($this, 'POST', '/17890001/replies')[0];
    expect($fbCall['body'])->toBe(['message' => 'Sí, lo tenemos en galón'])->and($fbCall['auth'])->toBe('Bearer EAAP-token-de-la-pagina')
        ->and(json_encode($fbCall['query']))->not->toContain('EAAP')
        ->and($igCall['body'])->toBe(['message' => '¡Gracias!'])
        ->and($row->json('data.status'))->toBe('done')->and($row->json('data.reply.body'))->toBe('Sí, lo tenemos en galón')
        ->and($row->json('data.reply.by'))->toBe($this->owner->name)->and($row->json('data.reply.from_network'))->toBeFalse();
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'inbox.comment_replied')->count())->toBe(2);
    $audit = (string) json_encode(DB::table('audit_logs')->where('action', 'inbox.comment_replied')->get());
    expect($audit)->not->toContain('galón');

    // Una falla de Meta vuelve en palabras; un comentario borrado no se contesta.
    $this->graphError = ['message' => 'Unsupported post request', 'code' => 100];
    $other = cmtRow($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$other->publicId()}/reply", ['text' => 'Hola'])
        ->assertUnprocessable()->assertJsonPath('message', 'El comentario ya no está en Facebook o Instagram.');
    $this->graphError = null;
    $removed = cmtRow($this, ['status' => SocialComment::REMOVED]);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$removed->publicId()}/reply", ['text' => 'Hola'])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$other->publicId()}/reply", ['text' => str_repeat('a', 1001)])->assertUnprocessable();
});

it('oculta y muestra con el campo de cada red y cambia el estado sin llamar a Meta', function () {
    $fb = cmtRow($this, ['external_id' => '111_222']);
    $ig = cmtRow($this, ['external_id' => '17890001', 'channel_account_id' => $this->instagram->id, 'network' => 'instagram']);

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$fb->publicId()}/hide", ['hidden' => true])->assertOk()->assertJsonPath('data.hidden', true);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$ig->publicId()}/hide", ['hidden' => true])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$fb->publicId()}/hide", ['hidden' => true])->assertOk(); // ya estaba: no llama otra vez
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$fb->publicId()}/hide", ['hidden' => false])->assertOk()->assertJsonPath('data.hidden', false);

    expect(array_column(cmtCalls($this, 'POST', '/111_222'), 'body'))->toBe([['is_hidden' => 'true'], ['is_hidden' => 'false']])
        ->and(array_column(cmtCalls($this, 'POST', '/17890001'), 'body'))->toBe([['hide' => 'true']]);

    $count = count($this->graph);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$fb->publicId()}/status", ['status' => 'done'])->assertOk()->assertJsonPath('data.status', 'done');
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$fb->publicId()}/status", ['status' => 'open'])->assertOk()->assertJsonPath('data.status', 'open');
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$fb->publicId()}/status", ['status' => 'removed'])->assertUnprocessable();
    expect(count($this->graph))->toBe($count);
});

it('escribe por privado una sola vez y dentro de los 7 días; la conversación entra a la bandeja', function () {
    $comment = cmtRow($this, ['external_id' => '111_222', 'author_id' => '4040', 'author_name' => 'Luisa Gómez']);

    $row = $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$comment->publicId()}/private", ['text' => 'Hola Luisa, te escribo por tu comentario.'])->assertOk();
    $sent = cmtCalls($this, 'POST', '/5551/messages');
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['body'])->toBe(['recipient' => ['comment_id' => '111_222'], 'message' => ['text' => 'Hola Luisa, te escribo por tu comentario.']])
        ->and($row->json('data.status'))->toBe('done')->and($row->json('data.can_private'))->toBeFalse()
        ->and($row->json('data.private.by'))->toBe($this->owner->name)->and($row->json('data.private.keyword'))->toBeNull();

    [$message, $conversation] = ($this->in)(fn () => [Message::query()->where('source_type', 'comment_reply')->sole(), Conversation::query()->where('channel_account_id', $this->messenger->id)->sole()]);
    expect($message->conversation_id)->toBe($conversation->id)->and($row->json('data.private.conversation_id'))->toBe($conversation->publicId())
        ->and($comment->refresh()->contact_id)->toBe($conversation->contact_id);

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$comment->publicId()}/private", ['text' => 'Otra vez'])
        ->assertUnprocessable()->assertJsonPath('reason', 'already');
    expect(cmtCalls($this, 'POST', '/5551/messages'))->toHaveCount(1);

    $old = cmtRow($this, ['commented_at' => now()->subDays(8)]);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$old->publicId()}/private", ['text' => 'Hola'])
        ->assertUnprocessable()->assertJsonPath('reason', 'stale');
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'inbox.comment_private_replied')->count())->toBe(1);
});

it('pide el borrador a la IA sin inventar cifras y sin enviar nada', function () {
    $comment = cmtRow($this, ['body' => '¿Cuánto vale el galón terracota?']);
    $ai = FakeAiGateway::install();
    $ai->replyJson(['texto' => '¡Hola! Te escribimos por privado con el precio del galón terracota.']);

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$comment->publicId()}/draft", ['mode' => 'public'])
        ->assertOk()->assertJsonPath('text', '¡Hola! Te escribimos por privado con el precio del galón terracota.');
    expect($ai->requests[0]['request']->feature)->toBe('comment_reply')->and(count($this->graph))->toBe(0);

    // Un precio que no está en el comentario ni en la publicación: se corrige una vez y, si sigue, no hay borrador.
    $ai->replyJson(['texto' => 'Cuesta $85.000 el galón.'])->replyJson(['texto' => 'Cuesta $85.000 el galón.']);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$comment->publicId()}/draft", ['mode' => 'private'])->assertUnprocessable();

    $ai->enabled = false;
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$comment->publicId()}/draft", ['mode' => 'public'])->assertStatus(503);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$comment->publicId()}/draft", ['mode' => 'otro'])->assertUnprocessable();
});

it('activa los comentarios de una página conectada antes y solo quien administra', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/accounts/{$this->messenger->publicId()}/subscribe")->assertOk();
    $subscribe = cmtCalls($this, 'POST', '/5551/subscribed_apps');
    expect($subscribe)->toHaveCount(1)->and((string) json_encode($subscribe[0]))->toContain('feed')
        ->and($this->messenger->refresh()->config['comments']['subscribed_at'])->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'channel.comments_subscribed')->count())->toBe(1);

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments")->assertOk();
    expect(collect($list->json('meta.accounts'))->firstWhere('network', 'facebook')['comments_since'])->not->toBeNull();

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->postJson("{$this->api}/inbox/comments/accounts/{$this->messenger->publicId()}/subscribe")->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/accounts/{$this->wa->publicId()}/subscribe")->assertNotFound();
});

it('lee y guarda las preguntas sugeridas de Messenger e Instagram en Meta', function () {
    $this->actingAs($this->owner)->getJson("{$this->api}/channels/{$this->messenger->publicId()}/ice-breakers")->assertOk()
        ->assertJsonPath('data.questions', ['¿Hacen envíos?', '¿Qué horario tienen?'])->assertJsonPath('data.max', 4)->assertJsonPath('data.question_max', 80);

    $this->actingAs($this->owner)->putJson("{$this->api}/channels/{$this->instagram->publicId()}/ice-breakers", [
        'questions' => ['  ¿Hacen   envíos? ', '¿hacen envíos?', '', 'Quiero ver el catálogo'],
    ])->assertOk()->assertJsonPath('data.questions', ['¿Hacen envíos?', 'Quiero ver el catálogo']);
    $saved = cmtCalls($this, 'POST', '/5551/messenger_profile');
    expect($saved)->toHaveCount(1)->and($saved[0]['query'])->toBe(['platform' => 'instagram'])
        ->and($saved[0]['auth'])->toBe('Bearer EAAP-token-de-la-pagina')
        ->and($saved[0]['body'])->toBe(['ice_breakers' => [['call_to_actions' => [
            ['question' => '¿Hacen envíos?', 'payload' => IceBreakers::PAYLOAD_PREFIX.'1'],
            ['question' => 'Quiero ver el catálogo', 'payload' => IceBreakers::PAYLOAD_PREFIX.'2'],
        ], 'locale' => 'default']]]);

    // Sin preguntas se quitan; más de 4 o una larga, no.
    $this->actingAs($this->owner)->putJson("{$this->api}/channels/{$this->messenger->publicId()}/ice-breakers", ['questions' => []])->assertOk();
    expect(cmtCalls($this, 'DELETE', '/5551/messenger_profile')[0]['body'])->toBe(['fields' => ['ice_breakers']]);
    $this->actingAs($this->owner)->putJson("{$this->api}/channels/{$this->messenger->publicId()}/ice-breakers", ['questions' => ['a', 'b', 'c', 'd', 'e']])->assertUnprocessable();
    $this->actingAs($this->owner)->putJson("{$this->api}/channels/{$this->messenger->publicId()}/ice-breakers", ['questions' => [str_repeat('a', 81)]])->assertUnprocessable();
    expect(DB::table('audit_logs')->where('action', 'channel.ice_breakers_saved')->count())->toBe(2);

    $this->graphError = ['message' => 'Permisos insuficientes', 'code' => 10];
    $this->actingAs($this->owner)->putJson("{$this->api}/channels/{$this->messenger->publicId()}/ice-breakers", ['questions' => ['Hola']])
        ->assertUnprocessable()->assertJsonPath('message', 'Permisos insuficientes');
    $this->graphError = null;

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->getJson("{$this->api}/channels/{$this->messenger->publicId()}/ice-breakers")->assertForbidden();
    $this->actingAs($this->owner)->getJson("{$this->api}/channels/{$this->wa->publicId()}/ice-breakers")->assertNotFound();
});

it('0.69.9: lee las preguntas sugeridas en los dos formatos de Meta y una lista vacía no borra lo que no entendió', function () {
    $read = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/channels/{$this->messenger->publicId()}/ice-breakers");

    // Formato nuevo con varios idiomas: el `default`.
    $this->iceBreakers = ['data' => [
        ['call_to_actions' => [['question' => 'Do you ship?', 'payload' => 'x']], 'locale' => 'en_US'],
        ['call_to_actions' => [['question' => '¿Hacen envíos?', 'payload' => 'igr_ib_1']], 'locale' => 'default'],
    ]];
    $read()->assertOk()->assertJsonPath('data.questions', ['¿Hacen envíos?']);
    // Formato de antes: preguntas sueltas en `ice_breakers`.
    $this->iceBreakers = ['data' => [['ice_breakers' => [['question' => '¿Tienen tienda física?', 'payload' => 'a'], ['question' => '¿Precio del galón?', 'payload' => 'b']]]]];
    $read()->assertOk()->assertJsonPath('data.questions', ['¿Tienen tienda física?', '¿Precio del galón?']);

    // Sin preguntas en Meta, guardar la lista vacía no llama a DELETE.
    $this->iceBreakers = ['data' => []];
    $read()->assertOk()->assertJsonPath('data.questions', []);
    $this->actingAs($this->owner)->putJson("{$this->api}/channels/{$this->messenger->publicId()}/ice-breakers", ['questions' => []])->assertOk();
    expect(cmtCalls($this, 'DELETE', '/5551/messenger_profile'))->toBe([]);

    // Un formato que no se entiende: se dice, y la lista vacía tampoco borra lo que hay en Meta.
    $this->iceBreakers = ['data' => [['algo_nuevo' => [['pregunta' => '¿Hacen envíos?']]]]];
    $read()->assertUnprocessable()->assertJsonPath('message', fn (string $m) => str_contains($m, 'formato que no conocemos'));
    $this->actingAs($this->owner)->putJson("{$this->api}/channels/{$this->messenger->publicId()}/ice-breakers", ['questions' => []])->assertUnprocessable();
    expect(cmtCalls($this, 'DELETE', '/5551/messenger_profile'))->toBe([]);
});

it('emite social.inbound sin el texto para las automatizaciones: preguntas sugeridas y menciones', function () {
    $tap = ['object' => 'instagram', 'entry' => [['id' => '1784', 'time' => now()->getTimestampMs(), 'messaging' => [[
        'sender' => ['id' => '7001'], 'recipient' => ['id' => '1784'], 'timestamp' => now()->getTimestampMs(),
        'postback' => ['mid' => 'ig_pb1', 'title' => '¿Hacen envíos a Pasto?', 'payload' => 'igr_ib_1'],
    ]]]]];
    $mention = ['object' => 'instagram', 'entry' => [['id' => '1784', 'time' => now()->getTimestampMs(), 'messaging' => [[
        'sender' => ['id' => '7001'], 'recipient' => ['id' => '1784'], 'timestamp' => now()->getTimestampMs(),
        'message' => ['mid' => 'ig_m1', 'attachments' => [['type' => 'story_mention', 'payload' => ['url' => 'https://cdn.test/m']]]],
    ]]]]];
    cmtPost($this, $tap)->assertOk();
    cmtPost($this, $mention)->assertOk();

    $events = $this->chRows($this->ws, "SELECT toJSONString(properties) AS p, contact_id FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'social.inbound' ORDER BY occurred_at, p");
    $props = array_map(fn (array $e) => json_decode($e['p'], true), $events);
    expect($props)->toHaveCount(2)
        ->and(collect($props)->pluck('type')->sort()->values()->all())->toBe(['button', 'story_mention'])
        ->and(collect($props)->firstWhere('type', 'button'))->toMatchArray(['button_payload' => 'igr_ib_1', 'channel' => 'instagram', 'provider' => 'meta_instagram', 'channel_account_id' => $this->instagram->publicId()])
        ->and($events[0]['contact_id'])->not->toBe('')
        ->and(json_encode($events))->not->toContain('Pasto');
    // WhatsApp sigue con su propio evento.
    expect($this->chRows($this->ws, "SELECT count() AS n FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'whatsapp.inbound'")[0]['n'])->toBe(0);
});

it('privacidad: exportar, borrar y fusionar incluyen los comentarios de la persona', function () {
    $comment = cmtRow($this, ['external_id' => '111_222', 'author_id' => '4040', 'author_name' => 'Luisa Gómez', 'body' => 'Quiero el terracota']);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$comment->publicId()}/private", ['text' => 'Hola Luisa'])->assertOk();
    $contact = ($this->in)(fn () => Contact::query()->findOrFail($comment->refresh()->contact_id));
    // Otro comentario de la misma persona en la misma página, sin contacto ligado.
    cmtRow($this, ['external_id' => '111_999', 'author_id' => '4040', 'body' => 'Y el azul?']);
    cmtRow($this, ['external_id' => '111_888', 'author_id' => '5050', 'body' => 'De otra persona']);

    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $contact));
    expect(collect($export['social_comments'])->pluck('comment')->sort()->values()->all())->toBe(['Quiero el terracota', 'Y el azul?']);

    // Fusionar: los comentarios ligados pasan a quien gana.
    ($this->in)(fn () => app(MergeContacts::class)->handle($this->contact, $contact, 'manual'));
    expect(DB::table('social_comments')->where('contact_id', $contact->id)->count())->toBe(0)
        ->and(DB::table('social_comments')->where('contact_id', $this->contact->id)->count())->toBe(1);

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->refresh()));
    expect(DB::table('social_comments')->where('workspace_id', $this->ws->id)->pluck('body')->count())->toBe(1)
        ->and(($this->in)(fn () => SocialComment::query()->sole()->body))->toBe('De otra persona');
});

it('la retención borra los comentarios de hace más de 730 días', function () {
    cmtRow($this, ['commented_at' => now()->subDays(731)]);
    $kept = cmtRow($this, ['commented_at' => now()->subDays(700)]);

    $this->artisan('igr:retention:purge')->assertSuccessful();

    expect(DB::table('social_comments')->pluck('id')->all())->toBe([$kept->id]);
});
