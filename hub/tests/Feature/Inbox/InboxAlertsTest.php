<?php

use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Bandeja 0.9.0: a quién se le avisa de un chat. Push con la app cerrada a quien lo tiene o, sin dueño, a quien eligió
 * «de todo el negocio» (con el texto desde la 0.77.0: `PushContentTest`; suena como mucho cada 2 minutos); el traspaso de la IA por el
 * centro de avisos con los canales de cada uno; y los números y el vistazo para el aviso con la app abierta.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->push = FakePushNotifier::install();
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
});

function alertsInbound($test, string $text, ?string $id = null)
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => $id ?? 'wamid.'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

function alertsChat($test): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->where('contact_id', $test->contact->id)->firstOrFail());
}

it('push a quien tiene el chat o, sin dueño, a quien escucha todos; suena como mucho cada 2 minutos', function () {
    // Sin nadie disponible el chat queda sin dueño: avisa al dueño del negocio (por defecto, «de todo el negocio»), no
    // al agente (por defecto, «solo las mías»).
    alertsInbound($this, '¿Tienen la pintura azul?')->assertOk();
    expect(array_column($this->push->sent, 'user'))->toBe([$this->owner->id])
        ->and($this->push->sent[0]['ring'])->toBeTrue()
        ->and($this->push->sent[0]['url'])->toContain('/bandeja/'.alertsChat($this)->publicId());

    // Dentro de los 2 minutos el aviso se actualiza con lo último, sin sonar (0.77.0; antes ese mensaje no se avisaba).
    alertsInbound($this, '¿Hola?')->assertOk();
    expect($this->push->sent)->toHaveCount(2)->and($this->push->sent[1]['ring'])->toBeFalse();
    $this->travel(3)->minutes();
    alertsInbound($this, '¿Siguen ahí?')->assertOk();
    expect($this->push->sent)->toHaveCount(3)->and($this->push->sent[2]['ring'])->toBeTrue();

    // Con dueño, solo a esa persona; si apaga el push de los chats en «Mis avisos», nada.
    $c = alertsChat($this);
    app(CurrentWorkspace::class)->run($this->ws, fn () => $c->forceFill(['assignee_id' => $this->agent->id])->save());
    $this->travel(3)->minutes();
    alertsInbound($this, 'Necesito el precio')->assertOk();
    expect(end($this->push->sent)['user'])->toBe($this->agent->id)->and($this->push->sent)->toHaveCount(4);

    $this->actingAs($this->agent)->putJson("{$this->api}/notices/preferences", ['settings' => ['conversations' => ['push' => false]]])->assertOk();
    $this->travel(3)->minutes();
    alertsInbound($this, '¿?')->assertOk();
    expect($this->push->sent)->toHaveCount(4);
});

it('los chats sin dueño: a quien eligió «de todo el negocio»; un agente, que solo ve los suyos, nunca', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $this->actingAs($admin)->putJson("{$this->api}/notices/preferences", ['settings' => ['conversations' => ['scope' => 'mine']]])->assertOk();
    $prefs = $this->actingAs($admin)->getJson("{$this->api}/notices/preferences")->assertOk();
    expect($prefs->json('settings.conversations.scope'))->toBe('mine')->and($prefs->json('can_choose_scope'))->toBeTrue()
        ->and($prefs->json('channels.conversations'))->toBe(['in_app', 'push', 'email', 'whatsapp']);

    alertsInbound($this, 'Hola')->assertOk();
    expect(array_column($this->push->sent, 'user'))->toBe([$this->owner->id]);

    // Si nadie quiere los de todo el negocio, igual se enteran quienes ven todos los chats (nunca queda sin aviso).
    $this->actingAs($this->owner)->putJson("{$this->api}/notices/preferences", ['settings' => ['conversations' => ['scope' => 'mine']]])->assertOk();
    $this->travel(3)->minutes();
    alertsInbound($this, '¿Hola?')->assertOk();
    expect(array_column(array_slice($this->push->sent, 1), 'user'))->toEqualCanonicalizing([$this->owner->id, $admin->id])
        ->and(array_column($this->push->sent, 'user'))->not->toContain($this->agent->id);
});

it('cuando la IA pasa el chat, avisa en la app a quien lo atiende con el motivo', function () {
    alertsInbound($this, 'Quiero hablar con alguien')->assertOk();
    $c = alertsChat($this);
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(UpdateConversation::class)->handoff($c, 'asked_for_person', 'ai', 'Pide hablar con una persona.'));

    $notice = app(CurrentWorkspace::class)->run($this->ws, fn () => Notice::query()->where('kind', 'conversation.handoff')->sole());
    expect($notice->user_id)->toBe($this->owner->id)
        ->and($notice->title)->toBe('La IA te pasó el chat de Ana')->and($notice->body)->toBe('El cliente pide hablar con alguien.')
        ->and($notice->subject_id)->toBe($c->id) // al borrar los datos de la persona se borra también el aviso
        ->and($notice->url)->toBe('/w/'.$this->ws->publicId().'/bandeja/'.$c->publicId());
});

it('los números de la pestaña y el vistazo del aviso, con los permisos del chat', function () {
    alertsInbound($this, 'Buenas, ¿cuánto cuesta el envío?')->assertOk();
    $c = alertsChat($this);

    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/badge")->assertOk()->assertExactJson(['unread' => 1, 'needs_person' => 0, 'waiting' => 1]);
    $this->actingAs($this->agent)->getJson("{$this->api}/inbox/badge")->assertOk()->assertExactJson(['unread' => 0, 'needs_person' => 0, 'waiting' => 0]);

    $peek = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}/peek")->assertOk();
    expect($peek->json())->toMatchArray(['id' => $c->publicId(), 'name' => 'Ana', 'channel' => 'whatsapp', 'preview' => 'Buenas, ¿cuánto cuesta el envío?', 'type' => 'text', 'assignee' => null]);
    $this->actingAs($this->agent)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}/peek")->assertNotFound();

    // La lista dice el tipo del último mensaje (para «Foto», «Audio»… cuando no hay texto).
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations")->assertOk();
    expect($list->json('data.0.preview.type'))->toBe('text');
});

it('un tipo de contacto propio con los avisos apagados no avisa ni se asigna; encendidos, sí (0.11.0)', function () {
    $type = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/relationship-types", ['name' => 'Proveedor de tintas', 'icon' => 'truck',
        'business' => true, 'marketing' => false, 'ai' => false, 'alerts' => false])->assertCreated()->json('key');
    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->contact->forceFill(['relationship' => $type])->save());

    alertsInbound($this, 'Le llegó el pedido de tintas')->assertOk();
    expect($this->push->sent)->toBe([])->and(alertsChat($this)->assignee_id)->toBeNull();

    $this->actingAs($this->owner)->patchJson("{$this->api}/contacts/relationship-types/{$type}", ['name' => 'Proveedor de tintas', 'icon' => 'truck',
        'business' => true, 'marketing' => false, 'ai' => false, 'alerts' => true])->assertOk();
    $this->travel(3)->minutes();
    alertsInbound($this, '¿Lo recibieron?')->assertOk();
    expect(array_column($this->push->sent, 'user'))->toBe([$this->owner->id]);
});
