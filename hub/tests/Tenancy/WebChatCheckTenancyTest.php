<?php

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;

require_once __DIR__.'/../Feature/Messaging/Support/WebChatCheckFixtures.php';

/*
 * «Comprobar quién es» en el chat de la web (0.90.0, hub/CLAUDE.md §4): dos negocios con la misma clienta y el mismo navegador. El chat, el
 * código, la comprobación, los topes y lo que ve el equipo de uno no sirven ni se ven en el otro.
 */
beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        checkSetUp($this);
        $this->{$k} = ['owner' => $this->owner, 'ws' => $this->ws, 'site' => $this->site, 'secret' => $this->secret, 'key' => $this->key, 'api' => $this->api, 'widget' => $this->widget, 'ana' => $this->ana];
    }
    $this->use = function (string $k): void {
        foreach ($this->{$k} as $name => $value) {
            $this->{$name} = $value;
        }
    };
});

it('el chat y el código de un negocio no abren nada en el otro', function () {
    ($this->use)('a');
    $a = checkAsked($this);
    checkPost($this, 'chat/check', ['chat_token' => $a, 'to' => 'ana@correo.co'])->assertOk();
    $code = checkLastCode();
    $this->travel(20)->seconds();

    ($this->use)('b');
    $b = checkAsked($this);
    // El chat de A con la clave de B.
    foreach (['chat/check' => ['to' => 'ana@correo.co'], 'chat/check/code' => ['code' => $code], 'chat/check/end' => []] as $path => $body) {
        checkPost($this, $path, ['chat_token' => $a] + $body)->assertStatus(401)->assertExactJson(['ok' => false, 'error' => 'chat_expired']);
    }
    // El código que le llegó de A, en su chat de B.
    checkPost($this, 'chat/check', ['chat_token' => $b, 'to' => 'ana@correo.co'])->assertOk();
    checkPost($this, 'chat/check/code', ['chat_token' => $b, 'code' => $code === checkLastCode() ? '000000' : $code])->assertStatus(422)->assertJsonPath('error', 'wrong_code');

    // Lo comprueba en A: en B sigue sin comprobar.
    ($this->use)('a');
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $a, 'code' => $code])->assertOk()->json('chat_token');
    expect(($this->in)(fn () => ChatIdentity::of(checkChat($this, $mine))))->toBe('proven')->and(checkChat($this, $mine)->contact_id)->toBe($this->ana->id);
    ($this->use)('b');
    expect(($this->in)(fn () => ChatIdentity::of(checkChat($this, $b))))->toBe('asks')->and(checkChat($this, $b)->contact_id)->not->toBe($this->ana->id);
    checkPoll($this, $mine)->assertStatus(401);
});

it('los topes de un negocio no le quitan los suyos al otro, y cada código sale por el suyo', function () {
    config(['igr-public.chat_check.per_address_per_hour' => 1]);
    ($this->use)('a');
    $a = checkAsked($this);
    checkPost($this, 'chat/check', ['chat_token' => $a, 'to' => 'ana@correo.co'])->assertOk();
    $this->travel(31)->seconds();
    checkPost($this, 'chat/check', ['chat_token' => $a, 'again' => true])->assertStatus(429);
    ($this->use)('b');
    checkPost($this, 'chat/check', ['chat_token' => checkAsked($this), 'to' => 'ana@correo.co'])->assertOk();
    foreach (['a', 'b'] as $k) {
        ($this->use)($k);
        ($this->in)(function () {
            expect(Message::query()->where('kind', 'authentication')->sole()->contact_id)->toBe($this->ana->id)->and(WebChatCheck::query()->whereNotNull('code_hash')->sole()->contact_id)->toBe($this->ana->id);
        });
    }
});

it('nadie pide ni ve la comprobación en un chat de otro negocio', function () {
    ($this->use)('a');
    $chat = checkChat($this, checkSay($this, 'Hola')->assertCreated()->json('chat_token'))->publicId();
    [$owner, $api] = [$this->b['owner'], $this->b['api']];
    $this->actingAs($owner)->postJson("{$api}/inbox/conversations/{$chat}/identity")->assertNotFound();
    $this->actingAs($owner)->getJson("{$api}/inbox/conversations/{$chat}/actions")->assertNotFound();
    $this->actingAs($owner)->postJson("{$this->api}/inbox/conversations/{$chat}/identity")->assertNotFound();
    ($this->in)(fn () => expect(WebChatCheck::query()->count())->toBe(0)->and(ConversationEvent::query()->where('kind', 'identity_check')->count())->toBe(0));
});
