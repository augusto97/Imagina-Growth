<?php

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\WebInstall;
use App\Domain\Sites\Web\WebLine;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\WebPages;

/*
 * El enlace para quien maneja la web (0.95.0, docs/diseno/en-cualquier-web.md §2.2): los pasos, el código y «Comprobar», sin cuenta y sin ver nada más
 * del negocio. Prefijo: «ipg».
 */

beforeEach(function () {
    $this->freezeSecond();
    config(['app.url' => 'https://app.growth.test', 'igr.urls.app' => 'https://app.growth.test', 'igr.urls.ingest' => 'https://in.growth.test']);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Ropa Demo');
    $this->actingAs($this->owner);
    $this->web = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $this->web->forceFill(['status' => Site::STATUS_PENDING, 'connected_at' => null, 'script_seen_at' => null])->save();
    $this->base = '/api/w/'.$this->ws->publicId().'/sites/'.$this->web->publicId();
});

/** Crea el enlace y devuelve su dirección, sin el dominio. */
function ipgLink(object $test): string
{
    $url = $test->postJson($test->base.'/web/link')->assertOk()->json('site.web.link.url');

    return (string) parse_url((string) $url, PHP_URL_PATH);
}

/** Sin sesión, como lo abre quien maneja la web. */
function ipgOpen(object $test, string $path): TestResponse
{
    app('auth')->forgetGuards();

    return $test->get($path);
}

it('muestra los pasos de su plataforma, el código y nada más del negocio', function () {
    $page = ipgOpen($this, ipgLink($this))->assertOk()->assertSee('Ropa Demo')->assertSee('mitienda.com')->assertSee('theme.liquid')->assertSee('Tienda online')
        ->assertSee(WebLine::code($this->web))->assertSee('Comprobar')->assertDontSee($this->owner->email)->assertDontSee('**')->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer');
    // Todo se lee sin JavaScript, y nada de afuera se carga.
    expect((string) $page->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")->and((string) $page->headers->get('Cache-Control'))->toContain('no-store')
        ->and(DB::table('sites')->where('id', $this->web->id)->value('status'))->toBe('pending');
});

it('se puede ver otra plataforma y Google Tag Manager sin cambiar lo del negocio', function () {
    $path = ipgLink($this);
    ipgOpen($this, $path.'?web=wix')->assertOk()->assertSee('Essential')->assertDontSee('theme.liquid');
    ipgOpen($this, $path.'?web=tag_manager')->assertOk()->assertSee('All Pages');
    ipgOpen($this, $path.'?web=inventada')->assertOk()->assertSee('theme.liquid');
    ipgOpen($this, $path.'?web[]=wix')->assertOk()->assertSee('theme.liquid');
    expect($this->web->refresh()->platform)->toBe('shopify');
});

it('comprueba desde ahí y dice qué pasó, con lo que hay que hacer', function () {
    $path = ipgLink($this);
    Http::fakeSequence('*')->pushResponse(WebPages::fake('shopify-sin-abrir'))->pushResponse(WebPages::fake('shopify', WebLine::code($this->web), ['content-security-policy' => "script-src 'self'"]))
        ->pushResponse(WebPages::fake('shopify', WebLine::code($this->web)));

    ipgOpen($this, $path)->assertDontSee('Tu web pide una contraseña');
    // Al recargar no se comprueba otra vez.
    $this->post($path)->assertStatus(303)->assertRedirect($path.'?visto=1#resultado');
    ipgOpen($this, $path.'?visto=1')->assertOk()->assertSee('Tu web pide una contraseña');
    $this->post($path, ['web' => 'wix'])->assertRedirect($path.'?visto=1&web=wix#resultado');
    ipgOpen($this, $path.'?visto=1')->assertSee('no deja cargar nuestro servidor')->assertSee('script-src')->assertSee('https://app.growth.test');
    $this->post($path);
    ipgOpen($this, $path)->assertSee('El código ya funciona');
    expect($this->web->refresh()->status)->toBe(Site::STATUS_CONNECTED);
    Http::assertSentCount(3);
});

it('Tiendanube va con Google Tag Manager, y comprobar desde esos pasos no dice que el código no está', function () {
    $path = ipgLink($this);
    ipgOpen($this, $path.'?web=tiendanube')->assertOk()->assertSee('Google GTM ID')->assertSee('HTML personalizado')->assertSee('tagmanager.google.com')->assertDontSee('Para la tienda')
        ->assertSee('https://ayuda.tiendanube.com/es_ES/google-ads/como-instalar-google-tag-manager-en-mi-tiendanube');

    // Quien maneja la web dijo que lo puso así: vale aunque el negocio no lo haya elegido en la app.
    Http::fake(['*' => WebPages::fake('shopify')]);
    foreach (['tag_manager', 'tiendanube'] as $web) {
        $this->post($path, ['web' => $web]);
        ipgOpen($this, $path.'?visto=1&web='.$web)->assertSee('publicaste los cambios')->assertDontSee('El código no está');
    }
    $this->post($path, ['web' => 'wix']);
    ipgOpen($this, $path.'?visto=1&web=wix')->assertSee('El código no está en esa página');
});

it('no dice de qué otra web es el código', function () {
    $mine = $this->scriptSite($this->ws, 'otra-del-negocio.com', 'wix');
    $path = ipgLink($this);
    Http::fake(['*' => WebPages::fake('shopify', WebLine::code($mine))]);
    $this->post($path);
    ipgOpen($this, $path.'?visto=1')->assertSee('Está el código de otra web')->assertDontSee('otra-del-negocio.com');
});

it('un enlace vencido, anulado, cambiado a mano o de una web quitada no abre los pasos', function () {
    $path = ipgLink($this);
    $token = basename($path);
    Http::fake();
    foreach ([substr($path, 0, -1).(str_ends_with($path, 'a') ? 'b' : 'a'), str_replace($token, str_repeat('0', 48), $path), str_replace($token, 'x', $path), $path.'x'] as $changed) {
        ipgOpen($this, $changed)->assertNotFound()->assertDontSee('Ropa Demo')->assertDontSee('web.js');
        $this->post($changed)->assertNotFound();
    }
    // La de otra web no sirve aquí.
    $other = $this->scriptSite($this->ws, 'segunda.com', 'wix');
    ipgOpen($this, '/p/'.$other->public_key.'/instalar/'.$token)->assertNotFound();

    $this->travel(31)->days();
    ipgOpen($this, $path)->assertStatus(410)->assertSee('Este enlace venció')->assertSee('Ropa Demo')->assertDontSee('web.js');
    $this->post($path)->assertStatus(410);

    // Otro nuevo sirve por 30 días más; el de antes sigue siendo distinto.
    $this->actingAs($this->owner);
    $fresh = ipgLink($this);
    expect($fresh)->not->toBe($path);
    ipgOpen($this, $fresh)->assertOk();
    $this->actingAs($this->owner);
    $this->deleteJson($this->base.'/web/link')->assertOk()->assertJsonPath('site.web.link', null);
    ipgOpen($this, $fresh)->assertNotFound();

    $this->actingAs($this->owner);
    $last = ipgLink($this);
    $this->web->refresh()->forceFill(['status' => Site::STATUS_DISCONNECTED])->save();
    ipgOpen($this, $last)->assertNotFound();
    Http::assertNothingSent();
});

it('pedirlo otra vez mientras sirve da el mismo enlace, con 30 días más', function () {
    $first = ipgLink($this);
    $this->travel(10)->days();
    $second = $this->postJson($this->base.'/web/link')->json('site.web.link');
    expect((string) parse_url((string) $second['url'], PHP_URL_PATH))->toBe($first)->and($second['expires_at'])->toBe(now()->addDays(30)->toIso8601String())
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'site.web_link_created')->count())->toBe(1);
});

it('lo crea y lo anula solo quien administra las webs', function () {
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent));
    $this->postJson($this->base.'/web/link')->assertForbidden();
    $this->deleteJson($this->base.'/web/link')->assertForbidden();
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    $this->actingAs($this->owner);
    $this->postJson('/api/w/'.$this->ws->publicId().'/sites/'.$store->publicId().'/web/link')->assertNotFound();
});

it('tiene topes por red y al comprobar, y lo dice sin perder los pasos', function () {
    $path = ipgLink($this);
    Http::fake(['*' => WebPages::fake('shopify')]);
    foreach (range(1, 10) as $i) {
        $this->post($path)->assertStatus(303);
    }
    $this->post($path)->assertStatus(429)->assertSee('Espera')->assertSee('theme.liquid');
    // Lo que gaste quien tiene el enlace no le quita intentos al dueño.
    $this->actingAs($this->owner);
    $this->postJson($this->base.'/web/check')->assertOk();
    foreach (range(1, 70) as $i) {
        $last = ipgOpen($this, $path);
    }
    $last->assertStatus(429);
});

it('no se guarda el enlace en la base: solo con qué se firma', function () {
    $token = basename(ipgLink($this));
    $row = app(CurrentWorkspace::class)->run($this->ws, fn () => WebInstall::query()->where('site_id', $this->web->id)->sole());
    expect(json_encode($row->getAttributes()))->not->toContain($token)->and(json_encode(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->pluck('changes')->all()))->not->toContain($token);
});
