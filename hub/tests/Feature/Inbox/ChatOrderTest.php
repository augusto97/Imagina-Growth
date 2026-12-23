<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Support\ChatOrder;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Los mensajes de un chat salen en el orden en que se escribieron (0.84.0, C5): por Imagina Whats sale uno por segundo y los que
 * esperaban volvían a la fila en cualquier orden; por Meta, si el primero recibía un error pasajero, los demás salían antes.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    Sleep::fake();
    Queue::fake([SendMessageJob::class]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->sent = [];
    $this->failing = []; // el texto que falla => cuántas veces más
    Http::fake(['graph.test/*' => function (HttpRequest $request) {
        $text = json_decode($request->body(), true)['text']['body'] ?? null;
        if ($text === null) {
            return Http::response(['success' => true]);
        }
        if (($this->failing[$text] ?? 0) > 0) {
            $this->failing[$text]--;

            return Http::response(['error' => ['message' => 'Service temporarily unavailable', 'code' => 2]], 503);
        }
        $this->sent[] = $text;

        return Http::response(['messages' => [['id' => 'wamid.OUT'.count($this->sent)]]]);
    }]);
    $this->chat = orderChat($this);
});

function orderChat($test, array $attrs = []): Conversation
{
    return ($test->in)(fn () => Conversation::query()->create($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->wa->id,
        'status' => 'open', 'ai_mode' => 'off', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now(), 'last_message_at' => now(), 'awaiting_since' => now()]));
}

/** El equipo escribe en el chat: queda en la fila. */
function orderSays($test, string $text, ?Conversation $chat = null): string
{
    $test->actingAs($test->owner)->postJson("/api/w/{$test->ws->publicId()}/inbox/conversations/".($chat ?? $test->chat)->publicId().'/messages',
        ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => $text])->assertCreated();

    return ($test->in)(fn () => (string) Message::query()->orderByDesc('id')->value('id'));
}

/** Un proceso toma ese mensaje de la fila. */
function orderWork($test, string $id): SendMessageJob
{
    return ($test->in)(function () use ($test, $id) {
        $job = (new SendMessageJob($test->ws->id, $id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    });
}

it('el que se toma antes de tiempo vuelve a la fila y espera al anterior', function () {
    [$one, $two, $three] = [orderSays($this, 'Claro, sí hay'), orderSays($this, 'Son 90 mil'), orderSays($this, '¿Te lo envío?')];

    orderWork($this, $three)->assertReleased(1);
    orderWork($this, $two)->assertReleased(1);
    expect($this->sent)->toBe([]);

    orderWork($this, $one)->assertNotReleased();
    orderWork($this, $three)->assertReleased(1);
    orderWork($this, $two)->assertNotReleased();
    orderWork($this, $three)->assertNotReleased();
    expect($this->sent)->toBe(['Claro, sí hay', 'Son 90 mil', '¿Te lo envío?']);
});

it('el que se toma antes de que el chat lo anote también espera al anterior', function () {
    [$one, $two] = [orderSays($this, 'Claro, sí hay'), orderSays($this, 'Son 90 mil')];
    ($this->in)(fn () => Message::query()->whereKey($two)->update(['conversation_id' => null]));

    orderWork($this, $two)->assertReleased(1);
    // Y no lo anota por su cuenta: de eso se encarga quien lo escribió.
    expect(($this->in)(fn () => Message::query()->find($two)->conversation_id))->toBeNull();
    orderWork($this, $one)->assertNotReleased();
    orderWork($this, $two)->assertNotReleased();
    expect($this->sent)->toBe(['Claro, sí hay', 'Son 90 mil']);
});

it('si Meta falla un momento con el primero, se reintenta a los pocos segundos y los demás salen después', function () {
    [$one, $two] = [orderSays($this, 'Claro, sí hay'), orderSays($this, 'Son 90 mil')];
    $this->failing['Claro, sí hay'] = 2;

    orderWork($this, $one)->assertReleased(5);
    orderWork($this, $two)->assertReleased(1);
    $this->travel(5)->seconds();
    orderWork($this, $one)->assertReleased(15);
    orderWork($this, $two)->assertReleased(1);
    $this->travel(15)->seconds();
    orderWork($this, $one)->assertNotReleased();
    orderWork($this, $two)->assertNotReleased();

    expect($this->sent)->toBe(['Claro, sí hay', 'Son 90 mil']);
});

it('si el primero no sale en minuto y medio, los demás no lo esperan más', function () {
    [$one, $two] = [orderSays($this, 'Claro, sí hay'), orderSays($this, 'Son 90 mil')];
    $this->failing['Claro, sí hay'] = 9;

    orderWork($this, $one)->assertReleased(5);
    orderWork($this, $two)->assertReleased(1);
    $this->travel(ChatOrder::WAIT_SECONDS - 5)->seconds();
    orderWork($this, $two)->assertReleased(1);
    $this->travel(6)->seconds();
    orderWork($this, $two)->assertNotReleased();

    expect($this->sent)->toBe(['Son 90 mil']);
});

it('si el primero no va a salir, no detiene a los demás', function (string $status) {
    [$one, $two] = [orderSays($this, 'Claro, sí hay'), orderSays($this, 'Son 90 mil')];
    ($this->in)(fn () => Message::query()->whereKey($one)->update(['status' => $status]));

    orderWork($this, $two)->assertNotReleased();

    expect($this->sent)->toBe(['Son 90 mil']);
})->with(['failed', 'deferred', 'skipped', 'delivered']);

it('mientras otro proceso está enviando el anterior, lo espera', function () {
    [$one, $two] = [orderSays($this, 'Claro, sí hay'), orderSays($this, 'Son 90 mil')];
    ($this->in)(fn () => Message::query()->whereKey($one)->update(['status' => 'sending']));

    // Termina mientras el segundo espera un instante: sale de una vez, sin volver a la fila.
    Sleep::whenFakingSleep(fn () => ($this->in)(fn () => Message::query()->whereKey($one)->update(['status' => 'sent'])));
    orderWork($this, $two)->assertNotReleased();

    expect($this->sent)->toBe(['Son 90 mil']);
});

it('otro chat, una campaña o una automatización no se esperan entre sí', function () {
    $person = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Luis', 'country' => 'CO', 'phone' => '+573009876543',
        'phone_bidx' => BlindIndex::phone($this->ws->id, '+573009876543')]));
    $other = orderChat($this, ['contact_id' => $person->id]);
    orderSays($this, 'Claro, sí hay');
    $two = orderSays($this, 'Hola', $other);
    ($this->in)(fn () => (new Message)->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'conversation_id' => $other->id,
        'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'flow', 'status' => 'queued', 'payload' => ['text' => 'x'],
        'queued_at' => now()->subMinute(), 'created_at' => now()->subMinute()])->save());

    orderWork($this, $two)->assertNotReleased();

    expect($this->sent)->toBe(['Hola']);
});

it('el que se vuelve a enviar sale después de los que ya estaban en la fila', function () {
    $one = orderSays($this, 'Claro, sí hay');
    ($this->in)(fn () => Message::query()->whereKey($one)->update(['status' => 'failed', 'error_code' => '2']));
    $this->travel(20)->seconds();
    $two = orderSays($this, 'Son 90 mil');
    $this->travel(1)->seconds();
    $path = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}/messages/";
    $public = ($this->in)(fn () => Message::query()->findOrFail($one)->publicId());
    $this->actingAs($this->owner)->postJson("{$path}{$public}/retry")->assertCreated();

    orderWork($this, $one)->assertReleased(1);
    orderWork($this, $two)->assertNotReleased();
    orderWork($this, $one)->assertNotReleased();

    expect($this->sent)->toBe(['Son 90 mil', 'Claro, sí hay']);
});

it('una campaña conserva sus esperas de siempre', function () {
    $id = ($this->in)(function () {
        $message = (new Message)->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'flow', 'status' => 'queued',
            'payload' => ['text' => 'Tu pedido va en camino', 'to' => '+573001234567'], 'queued_at' => now(), 'created_at' => now()]);
        $message->save();

        return $message->id;
    });
    $this->failing['Tu pedido va en camino'] = 1;

    orderWork($this, $id)->assertReleased(SendMessageJob::BACKOFF[0]);
});
