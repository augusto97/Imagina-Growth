<?php

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\TrackedLink;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Library\WhatsAppLibrary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/QuotePanelFixtures.php';

/*
 * Lo que de verdad le llega al cliente cuando se le manda una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.2), con un Meta de mentira: el botón
 * del chat, la plantilla «Tu cotización está lista» y el correo. El enlace sale corto con su propia clave, y esa clave no queda guardada.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-04 08:00', 'America/Bogota'));
    $this->setUpMessaging();
    $this->connectedSite($this->ws, 'tienda.test');
    $this->ana = $this->contact;
    app()->forgetInstance(TemplateRenderer::class);
    Http::fake([
        'graph.test/*/message_templates*' => Http::response(['id' => '777', 'status' => 'APPROVED', 'category' => 'UTILITY']),
        'graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]]),
    ]);
});

function sqwChat($test): Conversation
{
    return sqpIn($test, fn () => Conversation::query()->create(['workspace_id' => $test->ws->id, 'channel_account_id' => $test->wa->id, 'contact_id' => $test->ana->id, 'status' => 'open', 'ai_mode' => 'auto',
        'last_message_at' => now(), 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]));
}

/** @return list<array<string, mixed>> los mensajes que se le pidieron a Meta */
function sqwMessages(): array
{
    return Http::recorded(fn ($request) => str_ends_with($request->url(), '/messages'))->map(fn (array $r) => $r[0]->data())->values()->all();
}

function sqwToken($test, string $quote): string
{
    return sqpIn($test, fn () => QuoteLink::token(sqpQuote($test, $quote)));
}

function sqwUrl($test, string $quote): string
{
    return sqpIn($test, fn () => QuoteLink::url($test->ws, sqpQuote($test, $quote)));
}

it('en el chat llega un botón con su enlace corto, que lleva a la página y no guarda su clave', function () {
    sqwChat($this);
    $id = sqpMade($this)['id'];
    sqpSend($this, $id)->assertCreated()->assertJsonPath('via', 'chat');
    $short = 'https://go.test/c/'.sqwToken($this, $id);

    expect(sqwMessages())->toHaveCount(1)->and(sqwMessages()[0])->toMatchArray(['type' => 'interactive', 'to' => '573001234567'])
        ->and(sqwMessages()[0]['interactive'])->toMatchArray(['type' => 'cta_url', 'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => 'Ver la cotización', 'url' => $short]]])
        ->and(sqwMessages()[0]['interactive']['body']['text'])->toStartWith('Hola, Ana. Te comparto la cotización de Pintar la casa')->not->toContain('http')
        ->and(TrackedLink::withoutWorkspaceScope()->count())->toBe(0);
    $this->get('/c/'.sqwToken($this, $id))->assertRedirect(sqwUrl($this, $id))->assertHeader('Referrer-Policy', 'no-referrer');

    // En el chat del panel se lee lo que se mandó y sale con qué cotización es.
    $chat = sqpIn($this, fn () => Conversation::query()->sole());
    $sent = collect(sqpCall($this, 'GET', '/inbox/conversations/'.$chat->publicId())->assertOk()->json('messages'))->last();
    expect($sent['sell'] ?? null)->toMatchArray(['kind' => 'quote', 'status' => 'sent', 'quote' => $id]);
});

it('con un número no oficial el enlace va al final del texto', function () {
    sqpIn($this, fn () => ChannelAccount::query()->whereKey($this->wa->id)->firstOrFail()->forceFill(['provider' => 'imagina_whats', 'config' => ['api_url' => 'https://whats.test', 'token' => 'x']])->save());
    sqwChat($this);
    $id = sqpMade($this)['id'];
    expect(sqpCall($this, 'GET', "{$id}/route")->json('ways.0.button'))->toBeFalse();
});

it('por correo lleva el botón y el texto con el enlace corto', function () {
    $sent = $this->fakeSes();
    $id = sqpMade($this)['id'];
    sqpSend($this, $id, ['way' => 'email'])->assertCreated();
    $raw = quoted_printable_decode((string) collect($sent)->firstWhere('name', 'SendEmail')['Content']['Raw']['Data']);
    $short = 'https://go.test/c/'.sqwToken($this, $id);

    expect($raw)->toContain('href="'.$short.'"')->toContain('$1.200.000')->not->toContain('/cotizacion/')->and(TrackedLink::withoutWorkspaceScope()->count())->toBe(0);
});

it('«Tu cotización está lista» sale de la biblioteca, se manda a aprobar y llega con un botón a la página', function () {
    $made = sqpIn($this, fn () => app(InstallLibraryTemplate::class)->handle($this->ws->refresh(), 'wa_quote_ready', null, $this->owner->id));
    $asked = Http::recorded(fn ($request) => str_ends_with($request->url(), '/message_templates'))->map(fn (array $r) => $r[0]->data())->first();
    expect($made['whatsapp']['status'])->toBe('submitted')->and([$asked['name'], $asked['language'], $asked['category']])->toBe(['igr_quote_ready', 'es', 'UTILITY'])
        ->and(collect($asked['components'])->firstWhere('type', 'BUTTONS')['buttons'])->toBe([['type' => 'URL', 'text' => 'Ver la cotización', 'url' => 'https://go.test/c/{{1}}', 'example' => ['https://go.test/c/Ab3dEf7h']]]);

    $id = sqpMade($this)['id'];
    $route = sqpCall($this, 'GET', "{$id}/route")->json('ways.0');
    expect($route['via'])->toBe('template')->and($route['text'])->toContain('Pintar la casa')->toContain('1.200.000')->not->toContain('{{')->not->toContain('http');
    sqpSend($this, $id)->assertCreated()->assertJsonPath('via', 'template');
    $parts = array_map(fn (array $c) => array_column($c['parameters'], 'text'), sqwMessages()[0]['template']['components']);
    expect(end($parts))->toBe([sqwToken($this, $id)])->and($parts[0])->not->toContain('');
    $this->get('/c/'.end($parts)[0])->assertRedirect(sqwUrl($this, $id));
});

it('la plantilla sirve en los tres países y para cualquier negocio, y todas sus variables existen', function () {
    $entry = (array) TemplateLibrary::entry('wa_quote_ready');
    $text = (string) TemplateLibrary::attributes('wa_quote_ready')['body_text'];
    expect($entry['verticals'])->toBe(['all'])->and(array_map(WhatsAppLibrary::language(...), ['CO', 'MX', 'VE']))->toBe(['es', 'es_MX', 'es'])
        ->and(WhatsAppLibrary::compile($entry, $text)['examples'])->each->toBeString()->not->toBe('');
});

it('una sin título no deja un hueco en la plantilla', function () {
    sqpIn($this, fn () => app(InstallLibraryTemplate::class)->handle($this->ws->refresh(), 'wa_quote_ready', null, $this->owner->id));
    $id = sqpMade($this, ['title' => null])['id'];
    sqpSend($this, $id)->assertCreated()->assertJsonPath('via', 'template');
    $sent = array_map(fn (array $c) => array_column($c['parameters'], 'text'), sqwMessages()[0]['template']['components']);
    expect($sent[0])->each->not->toBe('')->and(sqpIn($this, fn () => WaTemplate::query()->count()))->toBe(1);
});
