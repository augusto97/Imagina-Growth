<?php

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;

require_once __DIR__.'/../Messaging/Support/WebChatCheckFixtures.php';

/*
 * «Comprobar quién es» en la bandeja (0.90.0, docs/diseno/conexiones-abiertas.md §6): el equipo ve con qué dato lo comprobó, a qué hora y
 * de quién es el chat, y lo puede pedir desde «Acciones». Nunca ve el correo completo que escribió ni el código.
 */
beforeEach(function () {
    checkSetUp($this);
    FakePushNotifier::install();
    $this->travelTo(now()->setTime(15, 42)); // las 10:42 en Bogotá
    $this->chats = "{$this->api}/inbox/conversations";
    $this->look = fn (string $token) => $this->actingAs($this->owner)->getJson("{$this->chats}/".checkChat($this, $token)->publicId())->assertOk();
    $this->actions = fn (string $token) => $this->actingAs($this->owner)->getJson("{$this->chats}/".checkChat($this, $token)->publicId().'/actions')->assertOk();
    $this->askFor = fn (string $token) => $this->actingAs($this->owner)->postJson("{$this->chats}/".checkChat($this, $token)->publicId().'/identity');
    $this->lines = fn (string $token) => collect(($this->look)($token)->json('events'))->where('kind', 'identity_check')->values();
    $this->reason = fn (string $token) => ($row = collect(($this->actions)($token)->json('actions'))->firstWhere('key', 'identity')) === null ? 'no sale' : $row['reason'];
});

it('el equipo ve «Comprobó su correo a las 10:42» y de quién es el chat', function () {
    $token = checkAsked($this);
    expect(($this->look)($token)->json('identity'))->toMatchArray(['state' => 'asked', 'channel' => null, 'to' => null, 'problem' => null])
        ->and(($this->lines)($token)->map(fn ($e) => [$e['data']['state'], $e['actor']['kind']])->all())->toBe([['asked', 'ai']]);

    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    expect(($this->look)($token)->json('identity'))->toMatchArray(['state' => 'asked', 'channel' => 'email', 'to' => 'a•••@correo.co', 'problem' => null]);

    $code = checkLastCode();
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $code])->assertOk()->json('chat_token');
    $chat = ($this->look)($mine);
    expect($chat->json('contact.name'))->toBe('Ana')
        ->and($chat->json('identity'))->toMatchArray(['state' => 'proven', 'channel' => 'email', 'to' => 'a•••@correo.co', 'at' => '2027-11-23T15:42:00+00:00', 'until' => '2027-11-24T15:42:00+00:00']);
    $line = ($this->lines)($mine)->last();
    expect($line['actor']['kind'])->toBe('contact')->and($line['data'])->toMatchArray(['state' => 'verified', 'channel' => 'email', 'to' => 'a•••@correo.co', 'name' => 'Ana'])
        // Ni el correo que escribió ni el código.
        ->and(json_encode($chat->json(), JSON_UNESCAPED_UNICODE))->not->toContain('ana@correo.co')->not->toContain($code);

    // Al otro día ya no vale.
    $this->travel(25)->hours();
    expect(($this->look)($mine)->json('identity'))->toBeNull();
});

it('si el código no salió, el equipo sabe por qué; quien escribe, no', function () {
    $token = checkAsked($this);
    $said = checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'nadie@correo.co'])->assertOk();
    expect(($this->look)($token)->json('identity'))->toMatchArray(['state' => 'asked', 'to' => 'n•••@correo.co', 'problem' => 'nobody'])
        ->and(($this->lines)($token)->last()['data'])->toMatchArray(['state' => 'unsent', 'channel' => 'email', 'to' => 'n•••@correo.co', 'reason' => 'nobody'])
        ->and(json_encode($said->json()))->not->toContain('nobody');

    // Salió, pero el correo lo devolvió después.
    $this->travel(31)->seconds();
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    expect(($this->look)($token)->json('identity.problem'))->toBeNull();
    ($this->in)(fn () => Message::query()->where('kind', 'authentication')->latest('id')->first()->forceFill(['status' => 'bounced'])->save());
    expect(($this->look)($token)->json('identity.problem'))->toBe('failed');
});

it('entró en la tienda con la cuenta de alguien: el equipo lo ve y el chat sigue sin comprobar', function () {
    $token = checkSay($this, 'Hola', null, ['user_token' => checkSession($this, $this->ana)])->assertCreated()->json('chat_token');
    expect(($this->lines)($token)->last()['data'])->toMatchArray(['state' => 'account', 'name' => 'Ana'])->and(($this->look)($token)->json('identity'))->toBeNull()
        ->and(checkChat($this, $token)->contact_id)->not->toBe($this->ana->id);
});

it('desde «Acciones», quien atiende lo pide: le llega un mensaje suyo con la tarjeta y se entera cuando lo comprueba', function () {
    ($this->in)(fn () => AgentSettings::query()->update(['enabled' => false]));
    $token = checkSay($this, '¿Cuándo llega mi pedido?')->assertCreated()->json('chat_token');
    $actions = ($this->actions)($token);
    expect(($this->reason)($token))->toBeNull()->and($actions->json('identity'))->toMatchArray(['widget' => $this->widget])->and($actions->json('identity.preview'))->toContain('tarjeta')->toContain('correo');

    ($this->askFor)($token)->assertCreated()->assertJsonPath('ok', true);
    $seen = checkPoll($this, $token)->assertJsonPath('check.step', 'to')->json('messages');
    expect(end($seen))->toMatchArray(['from' => 'person', 'text' => $actions->json('identity.preview')]);
    $check = ($this->in)(fn () => WebChatCheck::query()->sole());
    expect($check->asked_by)->toBe('team')->and($check->asked_user_id)->toBe($this->owner->id)
        ->and(($this->lines)($token)->last())->toMatchArray(['actor' => ['kind' => 'user', 'name' => 'Laura Pérez']])
        ->and(checkChat($this, $token)->ai_hold)->toBeNull(); // la IA estaba apagada: nada que pausar

    $this->travel(20)->seconds();
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk()->json('chat_token');
    expect(($this->in)(fn () => Notice::query()->where('kind', 'conversation.identity_verified')->sole()->user_id))->toBe($this->owner->id)
        ->and(($this->reason)($mine))->toBe('identity_done');
});

it('si la IA ya se lo había pedido, no queda otra tarjeta: la misma, y quien la pidió ahora también se entera', function () {
    $token = checkAsked($this);
    ($this->askFor)($token)->assertCreated();
    expect(($this->in)(fn () => WebChatCheck::query()->sole()))->asked_by->toBe('team')->asked_user_id->toBe($this->owner->id);
});

it('dice por qué no se puede, y sin mensaje no queda tarjeta', function () {
    $token = checkSay($this, 'Hola')->assertCreated()->json('chat_token');
    checkSwitch($this, $this->widget, false);
    expect(($this->reason)($token))->toBe('identity_off');
    ($this->askFor)($token)->assertStatus(422)->assertJsonPath('error', 'identity_off');

    checkSwitch($this, $this->widget, true);
    config(['mail.default' => 'log']);
    app('mail.manager')->forgetMailers();
    expect(($this->reason)($token))->toBe('identity_no_channel');
    config(['mail.default' => 'array']);
    app('mail.manager')->forgetMailers();

    $this->travel(2)->days();
    expect(($this->reason)($token))->toBe('identity_gone');
    ($this->askFor)($token)->assertStatus(422)->assertJsonPath('message', 'No ha escrito en las últimas 24 horas. Pídeselo cuando vuelva a escribir.');
    $this->travelBack();
    $this->travelTo('2027-11-23 15:42:00');

    ($this->in)(fn () => ChannelAccount::query()->where('channel', 'web')->update(['status' => 'paused']));
    expect(($this->reason)($token))->toBe('channel_down');
    ($this->askFor)($token)->assertStatus(422);
    expect(($this->in)(fn () => WebChatCheck::query()->count()))->toBe(0)->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'identity_check')->count()))->toBe(0);
});

it('en un sitio con el plugin de antes le pide que lo escriba, sin hablar de una tarjeta', function () {
    $token = checkSay($this, 'Hola', null, ['v' => 4])->assertCreated()->json('chat_token');
    expect(($this->actions)($token)->json('identity.preview'))->toContain('Escribe aquí tu correo')->not->toContain('tarjeta');
});

it('en WhatsApp la acción no sale, y solo la pide quien ve el chat', function () {
    $token = checkSay($this, 'Hola')->assertCreated()->json('chat_token');
    $chat = checkChat($this, $token);
    $wa = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay(),
        'channel_account_id' => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '300', 'config' => ['phone_number_id' => '300', 'access_token' => 'x']])->id]));
    $keys = collect($this->actingAs($this->owner)->getJson("{$this->chats}/{$wa->publicId()}/actions")->assertOk()->json('actions'))->pluck('key');
    expect($keys)->not->toContain('identity');
    $this->actingAs($this->owner)->postJson("{$this->chats}/{$wa->publicId()}/identity")->assertStatus(422);
    $this->actingAs($this->owner)->getJson("{$this->chats}/{$wa->publicId()}")->assertOk()->assertJsonPath('identity', null);

    $other = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($other)->postJson("{$this->chats}/{$chat->publicId()}/identity")->assertNotFound();
});
