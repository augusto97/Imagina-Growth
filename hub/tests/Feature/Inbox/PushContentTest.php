<?php

use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Jobs\PushInboundMessage;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Push\LogPushNotifier;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Notices\Models\Notice;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Lo que dice el aviso del celular (0.77.0, docs/avisos.md §2): quién escribió y qué, como WhatsApp, uno por chat que se
 * actualiza sin sonar por cada mensaje; el texto se apaga en «Mis avisos», y nada queda en los registros.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->push = FakePushNotifier::install();
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
});

/** @param array<string, mixed> $content */
function pushInbound($test, string|array $content): void
{
    $message = is_string($content) ? ['type' => 'text', 'text' => ['body' => $content]] : $content;
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), ...$message]],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

function pushChat($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->firstOrFail());
}

it('dice quién escribió y qué; los mensajes seguidos actualizan el mismo aviso sin volver a sonar', function () {
    pushInbound($this, '¿Tienen la pintura azul?');
    $chat = pushChat($this);
    expect($this->push->sent)->toHaveCount(1)
        ->and($this->push->sent[0])->toMatchArray(['user' => $this->owner->id, 'title' => 'Ana', 'body' => '¿Tienen la pintura azul?', 'ring' => true,
            'tag' => 'chat-'.$chat->publicId(), 'url' => '/w/'.$this->ws->publicId().'/bandeja/'.$chat->publicId()]);

    pushInbound($this, 'La necesito para el viernes');
    expect($this->push->sent)->toHaveCount(2)
        ->and($this->push->sent[1])->toMatchArray(['title' => 'Ana', 'body' => '2 mensajes · La necesito para el viernes', 'ring' => false, 'tag' => 'chat-'.$chat->publicId()]);

    $this->travel(3)->minutes();
    pushInbound($this, '¿Hola?');
    expect($this->push->sent[2])->toMatchArray(['body' => '3 mensajes · ¿Hola?', 'ring' => true]);
});

it('un trabajo que corre tarde no repite un mensaje que ya se avisó', function () {
    Queue::fake([PushInboundMessage::class]);
    pushInbound($this, 'Hola');
    pushInbound($this, '¿Cuánto cuesta?');
    // Cola propia (el webhook no espera al servicio de push) y solo con los ID: el texto no queda en la cola.
    Queue::assertPushedOn('messages:push', PushInboundMessage::class, fn (PushInboundMessage $j) => ! str_contains(serialize($j), 'cuesta') && ! str_contains(serialize($j), 'Ana'));
    $jobs = Queue::pushed(PushInboundMessage::class);
    expect($jobs)->toHaveCount(2);
    ($this->in)(fn () => $jobs->each(fn (PushInboundMessage $j) => app()->call([$j, 'handle'])));
    expect(array_column($this->push->sent, 'body'))->toBe(['2 mensajes · ¿Cuánto cuesta?']);
});

it('cada tipo de mensaje dice qué es', function (array $payload, string $line) {
    expect(ChatPreview::line($payload))->toBe($line);
})->with([
    'texto con saltos' => [['type' => 'text', 'text' => "Hola\n\n  buenas"], 'Hola buenas'],
    'botón' => [['type' => 'interactive', 'text' => 'Sí, quiero'], 'Sí, quiero'],
    'foto' => [['type' => 'image'], 'Foto'],
    'foto con pie' => [['type' => 'image', 'text' => 'Así quedó'], 'Foto: Así quedó'],
    'nota de voz' => [['type' => 'audio', 'transcript' => ['status' => 'pending']], 'Nota de voz'],
    'nota de voz transcrita' => [['type' => 'audio', 'transcript' => ['status' => 'done', 'text' => 'Quería saber el precio']], 'Nota de voz: Quería saber el precio'],
    'video' => [['type' => 'video'], 'Video'],
    'documento' => [['type' => 'document', 'media' => ['filename' => 'cotización.pdf'], 'text' => 'cotización.pdf'], 'Documento: cotización.pdf'],
    'documento con pie' => [['type' => 'document', 'media' => ['filename' => 'plano.pdf'], 'text' => 'Es este'], 'Documento: plano.pdf · Es este'],
    'documento sin nombre' => [['type' => 'document'], 'Documento'],
    'ubicación' => [['type' => 'location', 'location' => ['lat' => 4.6, 'lng' => -74.1, 'name' => 'Parque 93']], 'Ubicación: Parque 93'],
    'sticker' => [['type' => 'sticker'], 'Sticker'],
    'contacto' => [['type' => 'contacts', 'contacts' => [['name' => 'Luis Pérez', 'phones' => ['+573001112233']]]], 'Contacto: Luis Pérez'],
    'historia' => [['type' => 'story_reply', 'text' => '¡Qué lindo!'], 'Respondió a tu historia: ¡Qué lindo!'],
    'desconocido' => [['type' => 'other'], 'Mensaje que solo se ve en la app'],
]);

it('un documento que llega por WhatsApp guarda su nombre y sale en el aviso', function () {
    pushInbound($this, ['type' => 'document', 'document' => ['id' => 'm1', 'mime_type' => 'application/pdf', 'filename' => 'C:\\fotos\\pedido marzo.pdf']]);
    expect($this->push->sent[0]['body'])->toBe('Documento: pedido marzo.pdf');
});

it('recorta el texto sin partir palabras ni emojis, y el contenido nunca va vacío ni pasa del tope del push', function () {
    $family = '👨‍👩‍👧‍👦';
    $clip = PushMessage::clip(str_repeat('👍🏽', 200), 140);
    expect(grapheme_strlen($clip))->toBe(140)->and(str_replace('👍🏽', '', $clip))->toBe('…')
        ->and(str_replace($family, '', PushMessage::clip(str_repeat($family, 200), 140)))->toBe('…') // corta antes por peso, nunca por la mitad
        ->and(PushMessage::clip('Hola, quería saber si tienen disponible la pintura azul', 30))->toBe('Hola, quería saber si tienen…')
        ->and(PushMessage::clip('Hola', 140))->toBe('Hola');

    $huge = (new PushMessage(str_repeat($family, 100), '/w/ws_1/bandeja/cnv_1', str_repeat($family, 300), 'chat-1'))->payload();
    expect(strlen($huge))->toBeLessThan(2820)->and(json_decode($huge, true)['url'])->toBe('/w/ws_1/bandeja/cnv_1');

    // Un carácter roto (el nombre lo escribe el cliente) dejaba el push sin datos y el celular mostraba el texto genérico.
    $broken = json_decode((new PushMessage("Ana \xF0\x9F", '/w/x', "Hola \xC3"))->payload(), true);
    expect($broken)->toBeArray()->and($broken['title'])->toStartWith('Ana')->and($broken['body'])->toStartWith('Hola');
    // Un nombre con marcas de escritura de derecha a izquierda no puede voltear el resto del aviso.
    expect(PushMessage::clip("Ana\u{202E}txt", 80))->toBe('Anatxt');
});

it('sin nombre sale el teléfono: completo para quien puede ver los datos, enmascarado para un agente', function () {
    ($this->in)(fn () => $this->contact->forceFill(['first_name' => null, 'last_name' => null])->save());
    pushInbound($this, 'Hola');
    ($this->in)(fn () => $this->contact->fresh()->forceFill(['first_name' => null, 'last_name' => null])->save());
    ($this->in)(function () {
        $chat = pushChat($this);
        expect(ChatPreview::who($chat, true))->toBe('+57 300 1234567')
            ->and(ChatPreview::who($chat, false))->not->toContain('300 1234567')->toContain('*');
    });
});

it('con más de un canal dice por dónde escribió', function () {
    ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'instagram', 'provider' => 'meta_social',
        'display_name' => '@tienda', 'config' => [], 'status' => 'active']));
    pushInbound($this, 'Hola');
    expect($this->push->sent[0]['title'])->toBe('Ana · WhatsApp');
});

it('con «Mostrar el mensaje en el aviso» apagado sale de quién es, sin lo que escribió', function () {
    $prefs = $this->actingAs($this->owner)->getJson("{$this->api}/notices/preferences")->assertOk();
    expect($prefs->json('settings.conversations.preview'))->toBeTrue(); // se ve de entrada
    $this->actingAs($this->owner)->putJson("{$this->api}/notices/preferences", ['settings' => ['conversations' => ['preview' => false]]])->assertOk()
        ->assertJsonPath('settings.conversations.preview', false)->assertJsonPath('settings.conversations.push', true);

    pushInbound($this, '¿Tienen la pintura azul?');
    pushInbound($this, 'Es para mi mamá');
    expect($this->push->sent[0])->toMatchArray(['title' => 'Mensaje nuevo de Ana', 'body' => null])
        ->and($this->push->sent[1])->toMatchArray(['title' => 'Mensaje nuevo de Ana', 'body' => '2 mensajes sin leer']);

    // Tampoco en los demás avisos del chat: queda el motivo, no lo que dijo el cliente.
    ($this->in)(fn () => app(UpdateConversation::class)->handoff(pushChat($this), 'asked_for_person', 'ai'));
    expect(end($this->push->sent))->toMatchArray(['title' => 'La IA te pasó el chat de Ana', 'body' => 'El cliente pide hablar con alguien.']);
    ($this->in)(fn () => DeliverTeamNotice::for($this->ws, new TeamNotice(kind: 'agent.notify', group: 'conversations', title: 'Ana decidió comprar', body: 'Quiere dos galones azules',
        path: 'bandeja/x', dedupe: 'd1', userIds: [$this->owner->id], privateBody: true)));
    expect(end($this->push->sent))->toMatchArray(['title' => 'Ana decidió comprar', 'body' => null]);
});

it('una nota interna o la respuesta del equipo nunca salen en el aviso', function () {
    pushInbound($this, 'Hola');
    $chat = pushChat($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/notes", ['body' => 'Ojo: debe dos facturas'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/messages", ['type' => 'text', 'text' => 'Claro que sí', 'client_id' => (string) Str::uuid()])->assertSuccessful();
    ($this->in)(fn () => app(UpdateConversation::class)->handoff($chat->fresh(), 'asked_for_person', 'ai'));
    pushInbound($this, '¿Y entonces?');
    expect(json_encode($this->push->sent, JSON_UNESCAPED_UNICODE))->not->toContain('facturas')->not->toContain('Claro que sí')
        ->and(end($this->push->sent)['body'])->toBe('¿Y entonces?');
});

it('a quien no puede ver el chat no le llega nada de él', function () {
    pushInbound($this, 'Hola');
    $chat = pushChat($this);
    expect(array_column($this->push->sent, 'user'))->not->toContain($this->agent->id);

    // Lo tenía asignado y ahora solo consulta tableros: ni el mensaje nuevo ni lo que dijo el cliente.
    ($this->in)(fn () => $chat->forceFill(['assignee_id' => $this->agent->id])->save());
    $this->ws->users()->updateExistingPivot($this->agent->id, ['role' => WorkspaceRole::Viewer->value]);
    $this->push->sent = [];
    ($this->in)(fn () => app()->call([new PushInboundMessage($this->ws->id, $chat->id), 'handle']));
    expect($this->push->sent)->toBe([]);
    ($this->in)(fn () => DeliverTeamNotice::for($this->ws, new TeamNotice(kind: 'conversation.reminder', group: 'conversations', title: 'Vuelve al chat', body: null,
        path: 'bandeja/x', dedupe: 'd2', userIds: [$this->agent->id], quoteChat: $chat->id)));
    expect($this->push->sent)->toHaveCount(1)->and($this->push->sent[0]['body'])->toBeNull();
});

it('una nota de voz espera a su transcripción para decir qué dijo', function () {
    pushInbound($this, 'Hola');
    $this->push->sent = [];
    $message = ($this->in)(fn () => Message::query()->where('direction', 'in')->sole());
    $audio = ($this->in)(function () use ($message) {
        $copy = $message->replicate(['provider_message_id']);
        $copy->forceFill(['provider_message_id' => 'wamid.voz', 'payload' => ['type' => 'audio', 'media' => ['id' => 'm1'], 'transcript' => ['status' => 'pending']]])->save();

        return $copy;
    });
    Queue::fake([PushInboundMessage::class]);
    $chat = pushChat($this);
    ($this->in)(fn () => app()->call([new PushInboundMessage($this->ws->id, $chat->id), 'handle']));
    expect($this->push->sent)->toBe([]);
    Queue::assertPushed(PushInboundMessage::class, fn (PushInboundMessage $j) => $j->waits === 1);

    ($this->in)(fn () => $audio->forceFill(['payload' => [...(array) $audio->payload, 'transcript' => ['status' => 'done', 'text' => 'Quería saber el precio']]])->save());
    ($this->in)(fn () => app()->call([new PushInboundMessage($this->ws->id, $chat->id, 1), 'handle']));
    expect($this->push->sent[0]['body'])->toBe('Nota de voz: Quería saber el precio');

    // Si la transcripción no llega, el aviso sale igual (nunca se queda esperando).
    ($this->in)(fn () => $audio->replicate(['provider_message_id'])->forceFill(['provider_message_id' => 'wamid.voz2', 'payload' => ['type' => 'audio', 'transcript' => ['status' => 'pending']]])->save());
    ($this->in)(fn () => app()->call([new PushInboundMessage($this->ws->id, $chat->id, 4), 'handle']));
    expect(end($this->push->sent)['body'])->toBe('Nota de voz');
});

it('los demás avisos dicen quién es y qué pasó, y abren justo ese chat', function () {
    pushInbound($this, 'Quiero hablar con un asesor');
    $chat = pushChat($this);
    ($this->in)(fn () => app(UpdateConversation::class)->handoff($chat, 'asked_for_person', 'ai', 'Pide hablar con una persona.'));
    // Antes el enlace iba completo (https://…) y el service worker, que solo abre rutas de la app, mandaba al inicio.
    expect(end($this->push->sent))->toMatchArray(['title' => 'La IA te pasó el chat de Ana', 'body' => 'El cliente pide hablar con alguien. · «Quiero hablar con un asesor»',
        'url' => '/w/'.$this->ws->publicId().'/bandeja/'.$chat->publicId(), 'tag' => 'chat-'.$chat->publicId(), 'ring' => true]);

    // Lo que escribió el cliente va solo en el push: ni en la campana ni en el correo.
    expect(($this->in)(fn () => Notice::query()->where('kind', 'conversation.handoff')->sole()->body))->toBe('El cliente pide hablar con alguien.');

    // Cita y lead: su propia etiqueta, para que no se tapen con los chats.
    ($this->in)(fn () => DeliverTeamNotice::for($this->ws, new TeamNotice(kind: 'appointment.booked', group: 'appointments', title: 'Nueva cita: Asesoría', body: 'Ana agendó',
        path: 'agenda?cita=ap_1', dedupe: 'd3', subjectType: 'appointment', subjectId: '01ABC', userIds: [$this->owner->id])));
    expect(end($this->push->sent))->toMatchArray(['tag' => 'appointment-01ABC', 'body' => 'Ana agendó', 'url' => '/w/'.$this->ws->publicId().'/agenda?cita=ap_1']);
});

it('ni el texto ni el nombre quedan en los registros', function () {
    app()->instance(PushNotifier::class, new LogPushNotifier);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/push/subscriptions", ['endpoint' => 'https://fcm.googleapis.com/fcm/send/x',
        'keys' => ['p256dh' => rtrim(strtr(base64_encode("\x04".random_bytes(64)), '+/', '-_'), '='), 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]])->assertCreated();
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$lines) {
        $lines[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE);
    });
    pushInbound($this, '¿Tienen la pintura azul?');
    ($this->in)(fn () => app(UpdateConversation::class)->handoff(pushChat($this), 'asked_for_person', 'ai'));
    $all = implode("\n", $lines);
    expect($all)->toContain('igr.inbox.push')->not->toContain('pintura')->not->toContain('Ana');
});

it('al borrar los datos de una persona se van también los avisos de sus pagos sin chat', function () {
    ($this->in)(function () {
        foreach ([$this->contact->id, 'otra-persona'] as $subject) {
            Notice::query()->create(['user_id' => $this->owner->id, 'kind' => 'payment.received', 'title' => 'Ana pagó $ 150.000', 'subject_type' => 'contact', 'subject_id' => $subject]);
        }
        app(DeleteContactData::class)->handle($this->ws, $this->contact->fresh());
        expect(Notice::query()->pluck('subject_id')->all())->toBe(['otra-persona']);
    });
});
