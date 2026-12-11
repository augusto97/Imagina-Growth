<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Support\QuickReplyContent;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Respuestas rápidas completas (0.32.0, revisión de módulos C6): datos del contacto del chat en el texto (con las variables
 * y el motor de las plantillas), un archivo (el catálogo en PDF, el QR de Nequi) que sale como un adjunto del chat si el
 * canal lo manda, y la ubicación del local: como ubicación si el proveedor la manda y, si no, como texto con el enlace de
 * mapas.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00', 'America/Bogota'));
    Storage::fake(InboxMedia::DISK);
    URL::forceScheme('https');
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->graph = [];
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $this->graph[] = json_decode($r->body(), true);

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]);
    }]);
    $this->ws->forceFill(['settings' => ['business_profile' => ['address' => 'Cra 23 #45-10, Manizales']]])->save();
    $this->chat = qrChat($this, $this->contact, $this->wa);
});

function qrChat($test, Contact $contact, ChannelAccount $account): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id,
        'channel_account_id' => $account->id, 'status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addHours(20)]));
}

function qrCreate($test, array $body)
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/quick-replies", $body + ['shortcut' => 'hola', 'title' => 'Saludo', 'body' => '']);
}

function qrUse($test, Conversation $chat, string $reply, $user = null)
{
    return $test->actingAs($user ?? $test->owner)->postJson("{$test->api}/conversations/{$chat->publicId()}/quick-replies/{$reply}/use");
}

function qrPdf(string $name = 'catalogo.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
}

it('llena los datos del contacto del chat donde se usa, nunca los de otro, y sin correo ni teléfono', function () {
    $id = qrCreate($this, ['body' => "Hola {{ contacto.nombre | default: 'hola' }}, te esperamos en {{ tienda.direccion }}. {{ contacto.email }}{{ contacto.telefono }}"])
        ->assertCreated()->json('id');
    $beto = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Beto', 'country' => 'CO',
        'phone' => '+573009998877', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+573009998877')]));
    $other = qrChat($this, $beto, $this->wa);

    $ana = qrUse($this, $this->chat, $id)->assertOk()->json('data.text');
    $b = qrUse($this, $other, $id)->assertOk()->json('data.text');

    expect($ana)->toBe('Hola Ana, te esperamos en Cra 23 #45-10, Manizales.')
        ->and($b)->toBe('Hola Beto, te esperamos en Cra 23 #45-10, Manizales.')
        ->and($ana)->not->toContain('ana@ejemplo.com')->not->toContain('300');

    // Un contacto sin nombre: el respaldo.
    ($this->in)(fn () => Contact::query()->whereKey($beto->id)->update(['first_name' => null]));
    expect(qrUse($this, $other, $id)->json('data.text'))->toStartWith('Hola hola,');
});

it('no guarda variables que no existen en una respuesta rápida ni un texto que no se puede leer', function () {
    qrCreate($this, ['body' => 'Tu carrito: {{ carrito.url_restaurar }}'])->assertUnprocessable()->assertJsonValidationErrors('body');
    qrCreate($this, ['body' => 'Hola {{ contacto.nombre | inventado }}'])->assertUnprocessable()->assertJsonValidationErrors('body');
    qrCreate($this, ['body' => ''])->assertUnprocessable()->assertJsonValidationErrors('body');
    expect(QuickReplyContent::unknown('{{ contacto.nombre }} {{ tienda.url }} {{ pedido.numero }}'))->toBe(['pedido.numero']);
});

it('el archivo de la respuesta sale como un adjunto del chat, con su propia copia, y se borra con la respuesta', function () {
    $id = qrCreate($this, ['body' => 'Te comparto el catálogo, {{ contacto.nombre }}'])->json('id');
    $this->actingAs($this->owner)->post("{$this->api}/quick-replies/{$id}/file", ['file' => qrPdf()])->assertOk()
        ->assertJsonPath('attachment.name', 'catalogo.pdf')->assertJsonPath('attachment.kind', 'document');
    $stored = ($this->in)(fn () => QuickReply::query()->firstOrFail()->attachment);
    expect($stored['path'])->toStartWith("inbox/{$this->ws->id}/quick/");
    Storage::disk(InboxMedia::DISK)->assertExists($stored['path']);
    $this->actingAs($this->owner)->get("{$this->api}/quick-replies/{$id}/file")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $use = qrUse($this, $this->chat, $id)->assertOk()->json('data');
    expect($use['text'])->toBe('Te comparto el catálogo, Ana')
        ->and($use['upload'])->toMatchArray(['name' => 'catalogo.pdf', 'kind' => 'document', 'mime' => 'application/pdf'])
        ->and($use['attachment_blocked'])->toBeNull();

    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$this->chat->publicId()}/messages", [
        'type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $use['upload']['id'], 'text' => $use['text'],
    ])->assertSuccessful();
    $sent = collect($this->graph)->firstWhere('type', 'document');
    expect($sent['document']['filename'])->toBe('catalogo.pdf')->and($sent['document']['caption'])->toBe('Te comparto el catálogo, Ana');

    // Borrar la respuesta borra su archivo; el del mensaje es otra copia y se queda.
    $copy = (string) DB::table('message_attachments')->where('workspace_id', $this->ws->id)->value('disk_path');
    expect($copy)->toStartWith("inbox/{$this->ws->id}/out/");
    $this->actingAs($this->owner)->deleteJson("{$this->api}/quick-replies/{$id}")->assertOk();
    Storage::disk(InboxMedia::DISK)->assertMissing($stored['path']);
    Storage::disk(InboxMedia::DISK)->assertExists($copy);
});

it('cambiar o quitar el archivo borra el de antes, y un archivo que no se puede enviar no se guarda', function () {
    $id = qrCreate($this, ['body' => 'El QR de Nequi'])->json('id');
    $this->actingAs($this->owner)->post("{$this->api}/quick-replies/{$id}/file", ['file' => qrPdf('uno.pdf')])->assertOk();
    $first = ($this->in)(fn () => QuickReply::query()->firstOrFail()->attachment['path']);
    $this->actingAs($this->owner)->post("{$this->api}/quick-replies/{$id}/file", ['file' => UploadedFile::fake()->image('nequi.png')])->assertOk()
        ->assertJsonPath('attachment.kind', 'image');
    Storage::disk(InboxMedia::DISK)->assertMissing($first);

    $this->actingAs($this->owner)->post("{$this->api}/quick-replies/{$id}/file", ['file' => UploadedFile::fake()->createWithContent('x.html', '<html>hola</html>')])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $second = ($this->in)(fn () => QuickReply::query()->firstOrFail()->attachment['path']);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/quick-replies/{$id}/file")->assertOk()->assertJsonPath('attachment', null);
    Storage::disk(InboxMedia::DISK)->assertMissing($second);

    // Solo con un archivo y sin texto, quitarlo dejaría la respuesta vacía.
    $only = qrCreate($this, ['shortcut' => 'qr', 'title' => 'QR', 'body' => 'x'])->json('id');
    $this->actingAs($this->owner)->post("{$this->api}/quick-replies/{$only}/file", ['file' => qrPdf()])->assertOk();
    $this->actingAs($this->owner)->putJson("{$this->api}/quick-replies/{$only}", ['shortcut' => 'qr', 'title' => 'QR', 'body' => ''])->assertOk();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/quick-replies/{$only}/file")->assertUnprocessable();

    // Una respuesta nueva que solo lleva el archivo nace con él (multipart); sin texto ni archivo no se guarda.
    $this->actingAs($this->owner)->post("{$this->api}/quick-replies", ['shortcut' => 'catalogo', 'title' => 'Catálogo', 'body' => '', 'file' => qrPdf()], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('attachment.kind', 'document')->assertJsonPath('body', '');
    $this->actingAs($this->owner)->post("{$this->api}/quick-replies", ['shortcut' => 'nada', 'title' => 'Nada', 'body' => '', 'file' => UploadedFile::fake()->createWithContent('x.html', '<html>hola</html>')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    expect(($this->in)(fn () => QuickReply::query()->where('shortcut', 'nada')->exists()))->toBeFalse();
});

it('en un canal que no manda ese archivo lo dice y no lo deja a la espera', function () {
    $demo = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'demo',
        'display_name' => 'Demo', 'status' => 'active', 'external_id' => 'demo-1']));
    $chat = qrChat($this, $this->contact, $demo);
    $id = qrCreate($this, ['body' => 'El catálogo'])->json('id');
    $this->actingAs($this->owner)->post("{$this->api}/quick-replies/{$id}/file", ['file' => qrPdf()])->assertOk();

    $use = qrUse($this, $chat, $id)->assertOk()->json('data');
    expect($use['upload'])->toBeNull()->and($use['attachment_blocked'])->toBe('channel')->and($use['text'])->toBe('El catálogo');
});

it('la ubicación del local sale como ubicación por WhatsApp oficial y como texto con el mapa donde no se puede', function () {
    $place = ['lat' => 5.0689, 'lng' => -75.5174, 'name' => 'Pinturas Manizales', 'address' => 'Cra 23 #45-10'];
    $id = qrCreate($this, ['body' => 'Aquí estamos, {{ contacto.nombre }}', 'location' => $place])->assertCreated()
        ->assertJsonPath('location.name', 'Pinturas Manizales')->json('id');

    // WhatsApp oficial manda ubicaciones: va aparte, después del texto.
    $use = qrUse($this, $this->chat, $id)->assertOk()->json('data');
    expect($use['text'])->toBe('Aquí estamos, Ana')->and($use['location'])->toMatchArray(['lat' => 5.0689, 'lng' => -75.5174, 'name' => 'Pinturas Manizales']);
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$this->chat->publicId()}/messages", [
        'type' => 'location', 'client_id' => (string) Str::uuid(), 'location' => $use['location'],
    ])->assertSuccessful();
    $sent = collect($this->graph)->firstWhere('type', 'location');
    expect($sent['location'])->toBe(['latitude' => 5.0689, 'longitude' => -75.5174, 'name' => 'Pinturas Manizales', 'address' => 'Cra 23 #45-10']);
    $message = ($this->in)(fn () => Message::query()->where('direction', 'out')->sole());
    expect($message->payload['location']['name'])->toBe('Pinturas Manizales')
        // El texto (lo que lee la IA) lleva el enlace de mapas, rastreado como todo enlace que sale.
        ->and($message->payload['text'])->toContain('📍 Pinturas Manizales')->toContain('https://go.test/c/');

    // Un proveedor que no manda ubicaciones: va al final del texto, con el enlace de mapas.
    $demo = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'demo',
        'display_name' => 'Demo', 'status' => 'active', 'external_id' => 'demo-2']));
    $demoChat = qrChat($this, $this->contact, $demo);
    $use = qrUse($this, $demoChat, $id)->assertOk()->json('data');
    expect($use['location'])->toBeNull()
        ->and($use['text'])->toBe("Aquí estamos, Ana\n\n📍 Pinturas Manizales\nCra 23 #45-10\nhttps://www.google.com/maps/search/?api=1&query=5.0689,-75.5174");

    // Y una ubicación enviada por ese proveedor sale como texto (sin `location` en el mensaje).
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$demoChat->publicId()}/messages", [
        'type' => 'location', 'client_id' => (string) Str::uuid(), 'location' => $place,
    ])->assertSuccessful();
    $plain = ($this->in)(fn () => Message::query()->where('conversation_id', $demoChat->id)->where('direction', 'out')->sole());
    expect($plain->payload)->not->toHaveKey('location')->and($plain->payload['text'])->toContain('📍 Pinturas Manizales');

    qrCreate($this, ['shortcut' => 'mal', 'body' => 'x', 'location' => ['lat' => 200, 'lng' => 0]])->assertUnprocessable();
});

it('quien atiende usa las respuestas en sus chats, pero solo quien administra la bandeja las cambia', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $id = qrCreate($this, ['body' => 'Hola {{ contacto.nombre }}'])->json('id');

    $this->actingAs($agent)->postJson("{$this->api}/quick-replies", ['shortcut' => 'x', 'title' => 'X', 'body' => 'x'])->assertForbidden();
    $this->actingAs($agent)->post("{$this->api}/quick-replies/{$id}/file", ['file' => qrPdf()])->assertForbidden();
    $this->actingAs($agent)->getJson("{$this->api}/quick-replies")->assertOk()->assertJsonPath('meta.variables.0', 'contacto.nombre');
    // Un chat que no es suyo (sin asignar a él y sin ver todos): no lo abre.
    qrUse($this, $this->chat, $id, $agent)->assertNotFound();
    ($this->in)(fn () => Conversation::query()->whereKey($this->chat->id)->update(['assignee_id' => $agent->id]));
    expect(qrUse($this, $this->chat, $id, $agent)->assertOk()->json('data.text'))->toBe('Hola Ana');
});
