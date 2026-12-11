<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * Respuestas rápidas completas (0.32.0, C6, hub/CLAUDE.md §4): una respuesta, su archivo y sus datos no se leen, no se
 * cambian ni se usan desde otro espacio de trabajo, y nunca llevan datos de un contacto de otro espacio de trabajo.
 */

beforeEach(function () {
    Storage::fake(InboxMedia::DISK);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $chat = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => "300{$k}",
                'config' => ['waba_id' => "w{$k}", 'phone_number_id' => "300{$k}", 'access_token' => 'EAAB-prueba']]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => $k === 'a' ? 'Ana' : 'Beto', 'country' => 'CO']);

            return Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addHours(20)]);
        });
        $api = "/api/w/{$ws->publicId()}/inbox";
        $reply = $this->actingAs($owner)->postJson("{$api}/quick-replies", ['shortcut' => 'hola', 'title' => 'Hola', 'body' => "Hola {{ contacto.nombre }} de {$k}"])
            ->assertCreated()->json('id');
        $this->actingAs($owner)->post("{$api}/quick-replies/{$reply}/file", ['file' => UploadedFile::fake()->image("qr-{$k}.png")])->assertOk();
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'chat' => $chat, 'api' => $api, 'reply' => $reply];
    }
});

it('nadie lee, cambia, borra ni ve el archivo de una respuesta rápida de otro espacio de trabajo', function () {
    $this->actingAs($this->b->owner)->getJson("{$this->a->api}/quick-replies")->assertNotFound();
    $this->actingAs($this->b->owner)->putJson("{$this->b->api}/quick-replies/{$this->a->reply}", ['shortcut' => 'x', 'title' => 'X', 'body' => 'x'])->assertNotFound();
    $this->actingAs($this->b->owner)->deleteJson("{$this->b->api}/quick-replies/{$this->a->reply}")->assertNotFound();
    $this->actingAs($this->b->owner)->get("{$this->b->api}/quick-replies/{$this->a->reply}/file")->assertNotFound();
    $this->actingAs($this->b->owner)->deleteJson("{$this->b->api}/quick-replies/{$this->a->reply}/file")->assertNotFound();

    $mine = $this->actingAs($this->b->owner)->getJson("{$this->b->api}/quick-replies")->assertOk()->json('data');
    expect($mine)->toHaveCount(1)->and($mine[0]['id'])->toBe($this->b->reply);
    expect(app(CurrentWorkspace::class)->run($this->a->ws, fn () => QuickReply::query()->count()))->toBe(1);
});

it('no se usa una respuesta de otro espacio de trabajo ni en un chat de otro espacio de trabajo', function () {
    // La respuesta de A en un chat de B, y la de B en un chat de A.
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/conversations/{$this->b->chat->publicId()}/quick-replies/{$this->a->reply}/use")->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/conversations/{$this->a->chat->publicId()}/quick-replies/{$this->b->reply}/use")->assertNotFound();

    // Cada uno con su contacto y su archivo, copiado en su propio espacio de trabajo.
    $b = $this->actingAs($this->b->owner)->postJson("{$this->b->api}/conversations/{$this->b->chat->publicId()}/quick-replies/{$this->b->reply}/use")->assertOk()->json('data');
    expect($b['text'])->toBe('Hola Beto de b')->and($b['upload']['name'])->toBe('qr-b.png');
    $files = Storage::disk(InboxMedia::DISK)->allFiles("inbox/{$this->b->ws->id}");
    expect($files)->not->toBeEmpty()->each->toStartWith("inbox/{$this->b->ws->id}/");
    expect(Storage::disk(InboxMedia::DISK)->allFiles("inbox/{$this->a->ws->id}"))->toHaveCount(1);
});
