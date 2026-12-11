<?php

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\ChatToken;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/*
 * 0.32.0, revisión de módulos C9: el chat de la web muestra las fotos y los PDF que manda el negocio. El navegador del
 * plugin 0.1.11 pide `v=3` y recibe `media` con un enlace firmado que se renueva en cada consulta; el chat de antes
 * recibe el enlace dentro del texto. La foto de un producto que ya va en su tarjeta no se repite.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Storage::fake(InboxMedia::DISK);
    URL::forceScheme('https');
    $this->owner = $this->userWith2fa(['name' => 'Laura Pérez']);
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    [$this->site] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => '0.1.11'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws->fresh(), $fn);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets", ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated()->json('id');
    $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets/{$id}/activate")->assertOk();
    $this->widget = $id;
});

/** El visitante escribe desde el sitio; devuelve el `chat_token`. */
function cppWebStart($test): string
{
    return $test->call('POST', '/p/'.$test->site->public_key.'/chat/messages', [], [], [], [
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.2.1', 'HTTP_USER_AGENT' => 'Mozilla/5.0',
    ], json_encode(['aid' => 'aid-visita-0001', 'widget_id' => $test->widget, 'chat_token' => null, 'user_token' => null,
        'client_id' => 'c-'.Str::lower((string) Str::ulid()), 'text' => '¿Me mandas el catálogo?']))->assertCreated()->json('chat_token');
}

/** @return list<array<string, mixed>> */
function cppWebPoll($test, string $token, ?string $v): array
{
    $qs = http_build_query(array_filter(['t' => $token, 'v' => $v], fn ($x) => $x !== null));

    return $test->call('GET', '/p/'.$test->site->public_key.'/chat/messages?'.$qs, [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.2.1'])
        ->assertOk()->json('messages');
}

function cppWebChat($test, string $token): Conversation
{
    $cnv = ChatToken::verify($test->site, $token)['cnv'];

    return ($test->in)(fn () => Conversation::query()->whereKey(substr($cnv, 4))->firstOrFail());
}

it('el PDF que manda el equipo llega al chat de la web con un enlace firmado que se renueva; el chat de antes lo recibe en el texto', function () {
    $token = cppWebStart($this);
    $c = cppWebChat($this, $token);
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->assertOk();
    expect($detail->json('account.media_types'))->toBe(['image', 'document']);

    $pdf = UploadedFile::fake()->createWithContent('Catálogo 2027.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
    $upload = $this->actingAs($this->owner)->post("{$this->api}/inbox/conversations/{$c->publicId()}/attachments", ['file' => $pdf])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/messages", [
        'type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload->json('id'), 'text' => 'Aquí está',
    ])->assertCreated();

    // El chat 0.1.11 (`v=3`): el archivo aparte del texto, con su nombre.
    $last = collect(cppWebPoll($this, $token, '3'))->last();
    expect($last['text'])->toBe('Aquí está')
        ->and($last['media']['type'])->toBe('document')->and($last['media']['name'])->toBe('catalogo-2027.pdf')
        ->and($last['media']['url'])->toStartWith('https://')->toContain('/m/')->toContain('catalogo-2027.pdf?expires=');
    $first = $last['media']['url'];
    expect($this->get($first)->assertOk()->streamedContent())->toStartWith('%PDF');

    // El rediseño de la 0.26.0 (`v=2`) y el chat de los plugins 0.1.6 y 0.1.7: el enlace dentro del texto.
    foreach (['2', null] as $v) {
        $legacy = collect(cppWebPoll($this, $token, $v))->last();
        expect($legacy)->not->toHaveKey('media')
            ->and($legacy['text'])->toStartWith("Aquí está\n\ncatalogo-2027.pdf: https://")->toContain('/m/');
    }

    // Días después el enlace guardado venció, pero la consulta firma uno nuevo.
    $this->travel(26)->hours();
    $this->get($first)->assertForbidden();
    $again = collect(cppWebPoll($this, $token, '3'))->last()['media']['url'];
    expect($again)->not->toBe($first)->and($this->get($again)->assertOk()->streamedContent())->toStartWith('%PDF');
});

it('la foto de un producto no se repite si ya va en su tarjeta; el chat de antes la recibe como enlace', function () {
    Http::fake(['tienda.co/wp-json/*' => Http::response(['ok' => true, 'data' => ['products' => [
        ['id' => '11', 'name' => 'Camisa de lino', 'price' => '89000', 'regular_price' => '120000', 'sale_price' => '89000', 'stock_status' => 'instock',
            'url' => 'https://tienda.co/producto/camisa-lino/', 'image' => 'https://tienda.co/img/camisa.jpg', 'variations' => []],
    ]]])]);
    ($this->in)(fn () => DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id,
        'external_id' => '11', 'type' => 'simple', 'name' => 'Camisa de lino', 'permalink' => 'https://tienda.co/producto/camisa-lino/',
        'image_url' => 'https://tienda.co/img/camisa.jpg', 'price' => '89000', 'regular_price' => '120000', 'sale_price' => '89000', 'currency' => 'COP',
        'stock_status' => 'instock', 'status' => 'publish', 'content_hash' => md5('camisa'), 'created_at' => now(), 'updated_at' => now()]));
    $token = cppWebStart($this);
    $c = cppWebChat($this, $token);

    // La bandeja manda el producto con foto por la web (el chat de la web ya manda imágenes).
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$c->publicId()}/messages", [
        'type' => 'products', 'product_ids' => ['11'], 'client_id' => (string) Str::uuid(),
    ])->assertCreated()->assertJsonPath('sent', 1);

    $last = collect(cppWebPoll($this, $token, '3'))->last();
    expect($last['cards'][0])->toMatchArray(['kind' => 'product', 'title' => 'Camisa de lino', 'image' => 'https://tienda.co/img/camisa.jpg'])
        ->and($last)->not->toHaveKey('media')
        ->and($last['text'])->toContain('Camisa de lino');
    // Sin tarjetas (el chat de los plugins 0.1.6 y 0.1.7), la foto va como enlace al final.
    expect(collect(cppWebPoll($this, $token, null))->last()['text'])->toEndWith('Foto: https://tienda.co/img/camisa.jpg');
});

it('onsite/options avisa los sitios con el chat rediseñado pero sin fotos ni PDF (plugin anterior a la 0.1.11)', function () {
    $this->site->forceFill(['plugin_version' => '0.1.10'])->save();
    $chat = $this->actingAs($this->owner)->getJson("{$this->api}/onsite/options")->assertOk()->json('web_chat');
    expect($chat['media_plugin'])->toBe('0.1.11')
        ->and($chat['no_media_sites'])->toBe([['id' => $this->site->publicId(), 'name' => 'tienda.co', 'plugin_version' => '0.1.10']]);

    // El chat de antes ya tiene su propio aviso (`old_chat_sites`); con la 0.1.11, ninguno.
    $this->site->forceFill(['plugin_version' => '0.1.7'])->save();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/onsite/options")->assertOk()->json('web_chat.no_media_sites'))->toBe([]);
    $this->site->forceFill(['plugin_version' => '0.1.11'])->save();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/onsite/options")->assertOk()->json('web_chat.no_media_sites'))->toBe([]);
});
