<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\SendableFiles;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/*
 * Los archivos de la biblioteca que se pueden mandar (0.87.0, hub/CLAUDE.md §4): ni la lista del «@», ni usarlos en un chat, ni
 * el agente, ni el enlace llegan a los de otro espacio de trabajo, aunque allá estén marcados.
 */
beforeEach(function () {
    Storage::fake(InboxMedia::DISK);
    URL::forceScheme('https');
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        [$chat, $source] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => "300{$k}",
                'config' => ['waba_id' => "w{$k}", 'phone_number_id' => "300{$k}", 'access_token' => 'EAAB-prueba']]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'country' => 'CO']);
            Storage::disk(InboxMedia::DISK)->put("knowledge/{$ws->id}/precios.pdf", "precios de {$k}");

            return [Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addHours(20)]),
                KnowledgeSource::query()->create(['workspace_id' => $ws->id, 'kind' => 'file', 'title' => "Precios {$k}", 'file_name' => 'precios.pdf',
                    'file_path' => "knowledge/{$ws->id}/precios.pdf", 'bytes' => 100, 'status' => 'ready', 'sendable' => true])];
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'chat' => $chat, 'source' => $source, 'api' => "/api/w/{$ws->publicId()}/inbox"];
    }
});

it('nadie ve ni usa los archivos de otro espacio de trabajo', function () {
    $this->actingAs($this->b->owner)->getJson("{$this->a->api}/library-files")->assertNotFound();
    expect(array_column($this->actingAs($this->b->owner)->getJson("{$this->b->api}/library-files")->assertOk()->json('data'), 'label'))->toBe(['Precios b']);

    // El archivo de A en un chat de B, y el de B en un chat de A.
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/conversations/{$this->b->chat->publicId()}/library-files/{$this->a->source->publicId()}/use")->assertStatus(422);
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/conversations/{$this->a->chat->publicId()}/library-files/{$this->b->source->publicId()}/use")->assertNotFound();

    // Ni con el espacio de trabajo activo del otro: se pide con el suyo.
    expect(SendableFiles::find($this->b->ws->id, $this->a->source->publicId()))->toBeNull()
        ->and(array_map(fn ($f) => $f->label, SendableFiles::all($this->b->ws->id)))->toBe(['Precios b']);
});

it('el adjunto queda en la carpeta del negocio que lo usa, y el enlace abre solo ese archivo', function () {
    $upload = $this->actingAs($this->b->owner)->postJson("{$this->b->api}/conversations/{$this->b->chat->publicId()}/library-files/{$this->b->source->publicId()}/use")->assertOk()->json('data.upload');
    expect($upload['name'])->toBe('Precios b.pdf')->and(Storage::disk(InboxMedia::DISK)->allFiles("inbox/{$this->b->ws->id}"))->toHaveCount(1)
        ->and(Storage::disk(InboxMedia::DISK)->allFiles("inbox/{$this->a->ws->id}"))->toBe([]);

    app('auth')->forgetGuards();
    $file = SendableFiles::find($this->a->ws->id, $this->a->source->publicId());
    $link = SendableFiles::link($file);
    expect($this->get($link)->assertOk()->streamedContent())->toBe('precios de a');
    $this->get(str_replace($this->a->source->publicId(), $this->b->source->publicId(), $link))->assertForbidden();
});
