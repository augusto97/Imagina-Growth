<?php

use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;

/*
 * Comentarios al chat (0.32.0, C12; hub/CLAUDE.md §4): nadie lee ni cambia las reglas de la página de otro espacio de
 * trabajo, ni por su URL ni por la propia; y si la misma página está conectada en dos espacios de trabajo, cada uno
 * responde con sus reglas y su token, y el contacto, el chat y el mensaje quedan solo en el suyo.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test', 'igr-messaging.meta.app_secret' => 'meta-app-secret']);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $page = app(CurrentWorkspace::class)->run($ws, fn () => ChannelAccount::query()->create([
            'workspace_id' => $ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger', 'display_name' => "Página {$k}", 'status' => 'active',
            'external_id' => '5551', 'config' => ['page_id' => '5551', 'page_access_token' => "token-{$k}",
                'comment_replies' => ['enabled' => $k === 'a', 'rules' => [['keywords' => ['precio'], 'message' => "Hola desde {$k}"]]]],
        ]));
        $this->{$k} = compact('owner', 'ws', 'page');
    }
});

it('no deja leer ni cambiar las reglas de la página de otro espacio de trabajo', function () {
    Http::fake();
    foreach ([$this->a['ws']->publicId(), $this->b['ws']->publicId()] as $ws) {
        $url = "/api/w/{$ws}/channels/{$this->b['page']->publicId()}/comment-replies";
        $this->actingAs($this->a['owner'])->getJson($url)->assertNotFound();
        $this->actingAs($this->a['owner'])->putJson($url, ['enabled' => true, 'rules' => [['keywords' => ['gratis'], 'message' => 'x']]])->assertNotFound();
    }
    Http::assertNothingSent();
    $b = app(CurrentWorkspace::class)->run($this->b['ws'], fn () => ChannelAccount::query()->findOrFail($this->b['page']->id));
    expect($b->config['comment_replies']['enabled'])->toBeFalse()->and($b->config['comment_replies']['rules'][0]['keywords'])->toBe(['precio']);
});

it('responde solo con las reglas y el token de cada espacio de trabajo', function () {
    Http::fake(['graph.test/*' => Http::response(['recipient_id' => '7001', 'message_id' => 'm_PRIV'])]);
    $body = json_encode(['object' => 'page', 'entry' => [['id' => '5551', 'changes' => [['field' => 'feed', 'value' => [
        'item' => 'comment', 'verb' => 'add', 'comment_id' => '111_222', 'post_id' => '5551_900', 'message' => 'precio?', 'from' => ['id' => '4040'],
    ]]]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();

    // Un solo mensaje privado, con el token de A (después se pide el nombre del contacto nuevo, también con el de A).
    $posts = Http::recorded(fn ($r) => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages'))->values();
    expect($posts)->toHaveCount(1)->and($posts[0][0]->hasHeader('Authorization', 'Bearer token-a'))->toBeTrue()
        ->and($posts[0][0]['message']['text'])->toBe('Hola desde a');
    // B solo lee su propia publicación para «Comentarios» (0.53.0); nunca escribe con su token por la regla de A.
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && $r->hasHeader('Authorization', 'Bearer token-b'));
    $count = fn (array $side) => app(CurrentWorkspace::class)->run($side['ws'], fn () => [
        Message::query()->count(), Conversation::query()->count(), ContactIdentity::query()->where('type', 'messenger_psid')->count(),
    ]);
    expect($count($this->a))->toBe([1, 1, 1])->and($count($this->b))->toBe([0, 0, 0]);
});
