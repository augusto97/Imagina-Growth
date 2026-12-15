<?php

use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;

/*
 * «Comentarios» (0.53.0; hub/CLAUDE.md §4): cada espacio de trabajo ve y atiende solo sus comentarios; nadie contesta,
 * oculta, cambia ni pide el borrador de un comentario ajeno, ni activa o cambia las preguntas sugeridas de otra cuenta, ni
 * por la URL del otro ni por la propia. Si la misma página está en dos espacios de trabajo, el comentario queda en los dos,
 * cada uno con su cuenta.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test', 'igr-messaging.meta.app_secret' => 'meta-app-secret']);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        [$page, $comment] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $page = ChannelAccount::query()->create([
                'workspace_id' => $ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger', 'display_name' => "Página {$k}", 'status' => 'active',
                'external_id' => '5551', 'config' => ['page_id' => '5551', 'page_access_token' => "token-{$k}"],
            ]);
            $comment = SocialComment::query()->create(['workspace_id' => $ws->id, 'channel_account_id' => $page->id, 'network' => 'facebook',
                'external_id' => "111_{$k}", 'post_id' => '5551_900', 'author_id' => '4040', 'author_name' => "Persona {$k}", 'body' => "Comentario de {$k}",
                'status' => SocialComment::OPEN, 'hidden' => false, 'commented_at' => now()]);

            return [$page, $comment];
        });
        $this->{$k} = compact('owner', 'ws', 'page', 'comment');
    }
});

it('lista solo los comentarios y las cuentas del propio espacio de trabajo', function () {
    $list = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/inbox/comments?status=all")->assertOk();
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([$this->a['comment']->publicId()])
        ->and(collect($list->json('meta.accounts'))->pluck('id')->all())->toBe([$this->a['page']->publicId()])
        ->and($list->json('meta.open'))->toBe(['facebook' => 1]);
    // Filtrar por la cuenta de B no muestra nada de B.
    $other = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/inbox/comments?status=all&account={$this->b['page']->publicId()}")->assertOk();
    expect(collect($other->json('data'))->pluck('id')->all())->not->toContain($this->b['comment']->publicId());
    $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->b['ws']->publicId()}/inbox/comments")->assertNotFound(); // no es miembro: no existe para A
});

it('no deja actuar sobre un comentario ni una cuenta de otro espacio de trabajo', function () {
    Http::fake();
    foreach ([$this->a['ws']->publicId(), $this->b['ws']->publicId()] as $ws) {
        $base = "/api/w/{$ws}/inbox/comments/{$this->b['comment']->publicId()}";
        $as = $this->actingAs($this->a['owner']);
        $expected = 404; // por su propia URL no lo encuentra; por la de B, no es miembro
        $as->postJson("{$base}/reply", ['text' => 'Hola'])->assertStatus($expected);
        $as->postJson("{$base}/private", ['text' => 'Hola'])->assertStatus($expected);
        $as->postJson("{$base}/hide", ['hidden' => true])->assertStatus($expected);
        $as->postJson("{$base}/status", ['status' => 'done'])->assertStatus($expected);
        $as->postJson("{$base}/draft", ['mode' => 'public'])->assertStatus($expected);
        $as->postJson("/api/w/{$ws}/inbox/comments/accounts/{$this->b['page']->publicId()}/subscribe")->assertStatus($expected);
        $as->getJson("/api/w/{$ws}/channels/{$this->b['page']->publicId()}/ice-breakers")->assertStatus($expected);
        $as->putJson("/api/w/{$ws}/channels/{$this->b['page']->publicId()}/ice-breakers", ['questions' => ['x']])->assertStatus($expected);
    }
    Http::assertNothingSent();
    $b = app(CurrentWorkspace::class)->run($this->b['ws'], fn () => SocialComment::query()->findOrFail($this->b['comment']->id));
    expect($b->status)->toBe(SocialComment::OPEN)->and($b->hidden)->toBeFalse()->and($b->replied_at)->toBeNull();
});

it('la misma página en dos espacios de trabajo: el comentario queda en cada uno con su cuenta', function () {
    Http::fake(['graph.test/*' => Http::response(['permalink_url' => 'https://facebook.com/p/1'])]);
    $body = json_encode(['object' => 'page', 'entry' => [['id' => '5551', 'changes' => [['field' => 'feed', 'value' => [
        'item' => 'comment', 'verb' => 'add', 'comment_id' => '111_999', 'post_id' => '5551_901', 'message' => '¿Tienen envío?', 'from' => ['id' => '4041'],
    ]]]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();

    foreach (['a', 'b'] as $k) {
        $row = app(CurrentWorkspace::class)->run($this->{$k}['ws'], fn () => SocialComment::query()->where('external_id', '111_999')->sole());
        expect($row->workspace_id)->toBe($this->{$k}['ws']->id)->and($row->channel_account_id)->toBe($this->{$k}['page']->id);
        // Cada uno lee la publicación con su propio token.
        Http::assertSent(fn ($r) => $r->method() === 'GET' && $r->hasHeader('Authorization', "Bearer token-{$k}"));
    }
});
