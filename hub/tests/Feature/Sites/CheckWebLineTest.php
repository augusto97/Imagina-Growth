<?php

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\WebInstall;
use App\Domain\Sites\Web\WebLine;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Support\WebPages;

/*
 * «Ya lo pegué» (0.95.0, docs/diseno/en-cualquier-web.md §2.3): busca la línea en la página y contesta por qué no funciona. Prefijo: «cwl».
 */

beforeEach(function () {
    $this->freezeSecond();
    config(['app.url' => 'https://app.growth.test', 'igr.urls.ingest' => 'https://in.growth.test']);
    $this->ws = $this->workspaceFor($this->userWith2fa(), 'Ropa Demo');
    $this->actingAs($this->ws->users()->firstOrFail());
    $this->web = cwlPending($this->scriptSite($this->ws, 'mitienda.com', 'shopify'));
    $this->line = WebLine::code($this->web);
});

function cwlPending(Site $site): Site
{
    $site->forceFill(['status' => Site::STATUS_PENDING, 'connected_at' => null, 'script_seen_at' => null])->save();

    return $site;
}

/** Toca «Ya lo pegué» y devuelve lo que contesta. */
function cwlCheck(object $test, ?Site $site = null): TestResponse
{
    return $test->postJson('/api/w/'.$test->ws->publicId().'/sites/'.($site ?? $test->web)->publicId().'/web/check')->assertOk();
}

function cwlInstall(object $test): WebInstall
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => WebInstall::query()->where('site_id', $test->web->id)->sole());
}

it('la ve en la página de inicio y la web queda conectada', function () {
    Http::fake(['https://mitienda.com*' => WebPages::fake('shopify', $this->line)]);

    cwlCheck($this)->assertJsonPath('check.result', 'works_html')->assertJsonPath('site.status', 'connected')->assertJsonPath('site.web.line.state', 'ok')
        // Verla escrita no es una visita.
        ->assertJsonPath('site.web.line.visit_at', null);
    expect(cwlInstall($this)->html_seen_at?->equalTo(now()))->toBeTrue()->and(cwlInstall($this)->html_page)->toBe('/')
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'site.connected')->count())->toBe(1);
    // La pide sin la copia guardada, y una sola página.
    Http::assertSentCount(1);
    Http::assertSent(fn (ClientRequest $r): bool => preg_match('~^https://mitienda\.com/?\?\w+=\w{6,}$~', $r->url()) === 1);
});

it('si alguien acaba de abrir la web, funciona aunque no se vea escrita', function () {
    $this->web->forceFill(['status' => Site::STATUS_CONNECTED, 'connected_at' => now(), 'script_seen_at' => now()->subMinute()])->save();
    Http::fake(['*' => WebPages::fake('shopify')]);

    cwlCheck($this)->assertJsonPath('check.result', 'works_visit');
    expect(cwlInstall($this)->html_seen_at)->toBeNull();
});

it('no está en la página: mira hasta dos de adentro y lo dice', function () {
    Http::fake(['*' => WebPages::fake('shopify')]);

    cwlCheck($this)->assertJsonPath('check.result', 'absent')->assertJsonPath('check.tag_manager', false)->assertJsonPath('site.status', 'pending');
    Http::assertSentCount(3);
    // Nunca el carrito, el pago ni la cuenta.
    Http::assertNotSent(fn (ClientRequest $r): bool => preg_match('~cart|checkout|account~', $r->url()) === 1);
});

it('está en una página de adentro y no en la de inicio', function () {
    Http::fake(['https://mitienda.com/products/camiseta-azul*' => WebPages::fake('shopify', $this->line), '*' => WebPages::fake('shopify')]);

    cwlCheck($this)->assertJsonPath('check.result', 'inner_only')->assertJsonPath('check.page', '/products/camiseta-azul')->assertJsonPath('site.status', 'connected');
    expect(cwlInstall($this)->html_page)->toBe('/products/camiseta-azul');
});

it('está dos veces', function () {
    Http::fake(['*' => WebPages::fake('shopify', $this->line.$this->line)]);
    cwlCheck($this)->assertJsonPath('check.result', 'twice')->assertJsonPath('check.count', 2)->assertJsonPath('site.status', 'connected');
});

it('está el código de otra web, y solo dice cuál si es de este negocio', function () {
    $mine = $this->scriptSite($this->ws, 'otra.com', 'wix');
    $foreign = $this->scriptSite($this->workspaceFor($this->userWith2fa(), 'Otro negocio'), 'ajena.com', 'wix');
    Http::fakeSequence('*')->pushResponse(WebPages::fake('shopify', WebLine::code($mine)))->pushResponse(WebPages::fake('shopify', WebLine::code($foreign)))
        ->pushResponse(WebPages::fake('shopify', WebLine::code($foreign).$this->line));

    cwlCheck($this)->assertJsonPath('check.result', 'other')->assertJsonPath('check.name', 'otra.com')->assertJsonPath('site.status', 'pending');
    $other = cwlCheck($this)->assertJsonPath('check.result', 'other')->assertJsonPath('check.name', null);
    expect($other->getContent())->not->toContain('ajena')->not->toContain($foreign->public_key);
    // La nuestra y además la de otra: funciona, y sobra la otra.
    cwlCheck($this)->assertJsonPath('check.result', 'also_other')->assertJsonPath('site.status', 'connected');
});

it('quedó como texto o dentro de un comentario: está escrita y no hace nada', function (string $body) {
    Http::fake(['*' => WebPages::fake('shopify', str_replace('LINEA', $this->line, $body))]);
    cwlCheck($this)->assertJsonPath('check.result', 'as_text')->assertJsonPath('site.status', 'pending');
})->with(['comentada' => ['<!-- LINEA -->']]);

it('pegada en un texto se ve, pero no funciona', function () {
    Http::fake(['*' => WebPages::fake('shopify', '<p>'.e($this->line).'</p>')]);
    cwlCheck($this)->assertJsonPath('check.result', 'as_text');
});

it('un programa de caché que la carga después también vale', function () {
    Http::fakeSequence('*')->pushResponse(WebPages::fake('wordpress', str_replace('<script async src=', '<script type="rocketlazyloadscript" async data-rocket-src=', $this->line)))
        ->pushResponse(WebPages::fake('wordpress', '<script>cargar("'.WebLine::url($this->web).'")</script>'));
    cwlCheck($this)->assertJsonPath('check.result', 'works_html');
    cwlPending($this->web);
    cwlCheck($this)->assertJsonPath('check.result', 'works_html');
});

it('está, pero la web no deja cargar nuestro servidor: dice qué dirección y en qué parte', function () {
    Http::fake(['*' => WebPages::fake('shopify', $this->line, ['content-security-policy' => "script-src 'self'; connect-src *"])]);
    cwlCheck($this)->assertJsonPath('check.result', 'csp')->assertJsonPath('check.allow', ['script-src' => ['https://app.growth.test']])->assertJsonPath('check.says.copy.0', ['label' => 'script-src', 'value' => 'https://app.growth.test'])
        // No funciona: no se da por conectada, y la salud dice por qué.
        ->assertJsonPath('site.status', 'pending')->assertJsonPath('site.health_status.causes.0.key', 'line_blocked');
});

it('si solo no deja los mensajes, también lo dice', function () {
    Http::fake(['*' => WebPages::fake('shopify', $this->line, ['Content-Security-Policy' => 'script-src *; connect-src https://app.growth.test'])]);
    cwlCheck($this)->assertJsonPath('check.result', 'csp')->assertJsonPath('check.allow', ['connect-src' => ['https://in.growth.test']]);
});

it('no abre, pide contraseña o un firewall no nos deja mirarla', function (Closure $fake, string $result, array $more = []) {
    $asked = 0;
    Http::fake(function () use ($fake, &$asked) {
        $asked++;

        return $fake();
    });
    $check = cwlCheck($this)->assertJsonPath('check.result', $result)->assertJsonPath('site.status', 'pending')->json('check');
    // Si la de inicio no se puede leer, las de adentro tampoco: no insiste.
    expect($check)->toMatchArray($more)->and($asked)->toBe(1);
})->with([
    'no abre' => [fn () => throw new ConnectionException('cURL error 7: Failed to connect'), 'closed', ['reason' => 'unreachable']],
    'se demora' => [fn () => throw new ConnectionException('cURL error 28: timed out'), 'closed', ['reason' => 'timeout']],
    'responde con un error' => [fn () => Http::response('Error', 503), 'closed', ['reason' => 'http_error', 'status' => 503]],
    'pide contraseña' => [fn () => WebPages::fake('shopify-sin-abrir'), 'password'],
    'un firewall' => [fn () => WebPages::fake('firewall'), 'blocked', ['firewall' => 'cloudflare']],
]);

it('lleva a otra dirección que no está en la lista: se puede sumar', function () {
    Http::fake(['https://mitienda.com*' => Http::response('', 301, ['Location' => 'https://tienda-nueva.com/']), 'https://tienda-nueva.com/' => WebPages::fake('shopify', $this->line)]);
    cwlCheck($this)->assertJsonPath('check.result', 'moved')->assertJsonPath('check.to', 'tienda-nueva.com')->assertJsonPath('check.can_add', true)->assertJsonPath('site.status', 'pending');
});

const CWL_GTM = '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-ABC123"></iframe></noscript>';

it('con Google Tag Manager no dice que falta: pide la primera visita o publicar, sea la plataforma que sea', function (string $platform, string $page) {
    app(CurrentWorkspace::class)->run($this->ws, fn () => WebInstall::for($this->web)->forceFill(['via' => 'tag_manager'])->save());
    $this->web->forceFill(['platform' => $platform])->save();
    Http::fakeSequence('*')->pushResponse(WebPages::fake($page, CWL_GTM))->pushResponse(WebPages::fake($page));

    $there = cwlCheck($this)->assertJsonPath('check.result', 'tag_manager')->assertJsonPath('check.container', true)->assertJsonPath('check.says.tone', 'wait')->assertJsonPath('site.status', 'pending')->json('check.says');
    expect($there['title'])->toBe('Falta la primera visita')->and($there['text'])->toContain('Ábrela en otra pestaña')->toContain('publicar');
    // Ni siquiera está Google Tag Manager: se revisa su ID, y tampoco se dice que el código no está.
    $none = cwlCheck($this)->assertJsonPath('check.result', 'tag_manager')->assertJsonPath('check.container', false)->json('check.says');
    expect($none['text'])->toContain('GTM-')->and($none['title'].$none['text'])->not->toContain('no está');
    // En las de adentro tampoco se vería: no las abre.
    Http::assertSentCount(2);
})->with(['shopify' => ['shopify', 'shopify'], 'wix' => ['wix', 'wix'], 'a la medida' => ['other', 'a-la-medida']]);

it('en una Tiendanube el código siempre va con Google Tag Manager, aunque nadie lo haya dicho', function () {
    $this->web->forceFill(['platform' => 'tiendanube'])->save();
    Http::fakeSequence('*')->pushResponse(WebPages::fake('tiendanube', CWL_GTM))->pushResponse(WebPages::fake('tiendanube'))->pushResponse(WebPages::fake('tiendanube', CWL_GTM));

    cwlCheck($this)->assertJsonPath('check.result', 'tag_manager')->assertJsonPath('check.container', true)->assertJsonPath('site.web.via', 'code')->assertJsonPath('site.web.guides.tiendanube.tag_manager', true);
    expect(cwlCheck($this)->assertJsonPath('check.container', false)->json('check.says.text'))->toContain('Códigos externos');
    // La primera visita sí la conecta.
    $this->web->forceFill(['script_seen_at' => now()])->save();
    cwlCheck($this)->assertJsonPath('check.result', 'works_visit');
});

it('si la web usa Google Tag Manager y no se dijo dónde lo pusieron, sirven las dos respuestas', function () {
    Http::fake(['*' => WebPages::fake('a-la-medida', CWL_GTM)]);
    $says = cwlCheck($this)->assertJsonPath('check.result', 'absent')->assertJsonPath('check.tag_manager', true)->json('check.says');
    expect($says['title'])->not->toContain('no está')->and($says['tone'])->toBe('warning')->and($says['text'])->toContain('Google Tag Manager')->toContain('hayas publicado');
});

it('tiene un tope de intentos por web', function () {
    Http::fake(['*' => WebPages::fake('shopify')]);
    foreach (range(1, 12) as $i) {
        cwlCheck($this);
    }
    $this->postJson('/api/w/'.$this->ws->publicId().'/sites/'.$this->web->publicId().'/web/check')->assertStatus(429)->assertHeader('Retry-After');
    RateLimiter::clear('igr-web-check:'.$this->web->id);
    cwlCheck($this);
});

it('no la revisa quien no administra las webs, ni en una con el plugin o de otro negocio', function () {
    Http::fake();
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    $foreign = $this->scriptSite($this->workspaceFor($this->userWith2fa(), 'Otro'), 'ajena.com', 'wix');
    $base = '/api/w/'.$this->ws->publicId().'/sites/';
    $this->postJson($base.$store->publicId().'/web/check')->assertNotFound();
    $this->postJson($base.$foreign->publicId().'/web/check')->assertNotFound();
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent));
    $this->postJson($base.$this->web->publicId().'/web/check')->assertForbidden();
    Http::assertNothingSent();
});
