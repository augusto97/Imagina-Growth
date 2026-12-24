<?php

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Support\SentFiles;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «@» en el editor (0.87.0, docs/diseno/agente-pregunta-equipo.md §4): quien atiende saca un archivo de la biblioteca y queda
 * adjunto en ese chat, como si lo hubiera subido. Solo los que el negocio marcó.
 */
beforeEach(function () {
    Storage::fake('local');
    URL::forceScheme('https');
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->graph = [];
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $this->graph[] = json_decode($r->body(), true);

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]);
    }]);
    $this->list = libraryFile($this->ws->id, 'Lista de precios 2027', ['sendable' => true, 'send_when' => 'cuando pidan precios']);
    $this->chat = libraryChat($this, $this->wa);
});

function libraryFile(string $workspaceId, string $title, array $more = [], string $extension = 'pdf'): KnowledgeSource
{
    $path = "knowledge/{$workspaceId}/".strtolower((string) Str::ulid()).'.'.$extension;
    Storage::disk('local')->put($path, 'contenido de '.$title);

    return KnowledgeSource::withoutWorkspaceScope()->create($more + ['workspace_id' => $workspaceId, 'kind' => 'file', 'title' => $title, 'file_name' => 'v3.'.$extension,
        'file_path' => $path, 'bytes' => 2048, 'status' => 'ready']);
}

function libraryChat($test, ChannelAccount $account): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id,
        'channel_account_id' => $account->id, 'status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addHours(20)]));
}

function libraryUse($test, KnowledgeSource $source, ?Conversation $chat = null, $user = null)
{
    return $test->actingAs($user ?? $test->owner)->postJson("{$test->api}/conversations/".($chat ?? $test->chat)->publicId()."/library-files/{$source->publicId()}/use");
}

it('la lista trae solo los archivos marcados, con lo que ayuda a elegir', function () {
    libraryFile($this->ws->id, 'Costos internos');
    libraryFile($this->ws->id, 'Carta', ['sendable' => true, 'send_name' => 'Carta de postres'], 'jpg');

    $data = $this->actingAs($this->owner)->getJson("{$this->api}/library-files")->assertOk()->json('data');
    expect(array_column($data, 'label'))->toBe(['Carta de postres', 'Lista de precios 2027'])
        ->and($data[1])->toBe(['id' => $this->list->publicId(), 'label' => 'Lista de precios 2027', 'name' => 'Lista de precios 2027.pdf', 'kind' => 'document', 'size' => 2048, 'when' => 'cuando pidan precios']);
});

it('queda adjunto en el chat y sale con su nombre, sin que la IA lo mande otra vez', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $agent->id])->save());
    $data = libraryUse($this, $this->list, user: $agent)->assertOk()->json('data');
    expect($data['text'])->toBe('')->and($data['upload'])->toMatchArray(['name' => 'Lista de precios 2027.pdf', 'kind' => 'document', 'mime' => 'application/pdf']);

    $this->postJson("{$this->api}/conversations/{$this->chat->publicId()}/messages", ['type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $data['upload']['id'], 'text' => 'Aquí va'])->assertCreated();
    expect($this->graph[0]['document'])->toMatchArray(['filename' => 'Lista de precios 2027.pdf', 'caption' => 'Aquí va']);

    // El chat guarda qué archivo fue: el agente sabe que ya lo tiene.
    $event = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'message')->firstOrFail());
    expect($event->actor)->toBe($agent->id)->and($event->data['file']['source'])->toBe($this->list->publicId())
        ->and(($this->in)(fn () => array_column(SentFiles::since($this->chat, now()->subHour()), 'name')))->toBe(['Lista de precios 2027.pdf']);

    // Borrar el mensaje no toca el archivo de la biblioteca.
    expect(Storage::disk('local')->exists((string) $this->list->file_path))->toBeTrue();
});

it('en un canal que no recibe archivos deja el nombre y el enlace para escribirlo', function () {
    $zender = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'zender', 'display_name' => 'Zender',
        'status' => 'active', 'is_default' => false, 'external_id' => 'z-1', 'config' => ['url' => 'https://zender.test', 'secret' => 'z', 'account' => '1']]));
    $data = libraryUse($this, $this->list, libraryChat($this, $zender))->assertOk()->json('data');

    expect($data['upload'])->toBeNull()->and($data['text'])->toStartWith('Lista de precios 2027: https://');
    // Pedido como enlace, también donde sí salen archivos: el editor está en un momento en que solo se puede escribir.
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$this->chat->publicId()}/library-files/{$this->list->publicId()}/use", ['link' => true])
        ->assertOk()->assertJsonPath('data.upload', null)->assertJsonPath('data.text', $data['text']);

    app('auth')->forgetGuards();
    expect($this->get(Str::after($data['text'], 'Lista de precios 2027: '))->assertOk()->streamedContent())->toBe('contenido de Lista de precios 2027');
});

it('uno sin marcar, borrado o sin su archivo no se puede usar, y dice qué hacer', function () {
    $hidden = libraryFile($this->ws->id, 'Costos internos');
    libraryUse($this, $hidden)->assertStatus(422)->assertJsonPath('message', 'Ese archivo ya no está para mandar. Elige otro o márcalo en la biblioteca del agente.');

    Storage::disk('local')->delete((string) $this->list->file_path);
    libraryUse($this, $this->list)->assertStatus(422);
    $this->list->delete();
    libraryUse($this, $this->list)->assertStatus(422);
    expect(($this->in)(fn () => Message::query()->where('direction', 'out')->count()))->toBe(0);
});

it('quien solo mira no usa la bandeja, y quien atiende solo sus chats no llega a otros', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->getJson("{$this->api}/library-files")->assertForbidden();
    libraryUse($this, $this->list, user: $viewer)->assertForbidden();

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $this->owner->id])->save());
    libraryUse($this, $this->list, user: $agent)->assertNotFound();
});
