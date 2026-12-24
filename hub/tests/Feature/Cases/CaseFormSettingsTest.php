<?php

use App\Domain\Cases\Support\CaseForm;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\PublicWidgetConfig;
use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFormFixtures.php';

/*
 * Lo que el dueño prende y ajusta del formulario (0.91.0, docs/diseno/casos-pqr-ayuda.md §5): verlo antes de prenderlo, su enlace, dónde ponerlo y
 * la plantilla «Novedad de tu caso» para avisar por WhatsApp. Ayudas con el prefijo `cfs`.
 */

uses(MessagingFixtures::class);

beforeEach(fn () => casSetup($this));

function cfsApi($test, string $path = ''): string
{
    return "/api/w/{$test->ws->publicId()}/cases/form{$path}";
}

function cfsGet($test): array
{
    return $test->actingAs($test->owner)->getJson(cfsApi($test))->assertOk()->json();
}

/** Meta de mentira: contesta con ese estado, o dice por qué no la recibe. */
function cfsMeta(string $status = 'PENDING', ?string $error = null): void
{
    Http::fake(['graph.test/*/message_templates*' => $error !== null
        ? Http::response(['error' => ['message' => $error]], 400) : Http::response(['id' => '777', 'status' => $status, 'category' => 'UTILITY'])]);
}

function cfsSent(): int
{
    return Http::recorded(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/message_templates'))->count();
}

function cfsChat($test, array $more = []): OnsiteWidget
{
    return casIn($test, fn () => OnsiteWidget::query()->create($more + ['workspace_id' => $test->ws->id, 'name' => 'Chat', 'kind' => 'web_chat', 'status' => 'active', 'content' => ['title' => 'Hola'], 'design' => [], 'targeting' => []]));
}

it('viene apagado; al prenderlo la página abre, y queda anotado quién lo hizo', function () {
    $before = cfsGet($this);
    expect($before['settings'])->toBe(['on' => false, 'title' => null, 'intro' => null, 'index' => false, 'chat' => false])
        ->and($before['default_title'])->toBe('Peticiones, quejas y reclamos')->and($before['url'])->toBe(CaseForm::url($this->ws->refresh()))->and($before['qr'])->toStartWith('data:image/svg+xml;base64,')
        ->and(array_column($before['kinds'], 'label'))->toBe(['Petición', 'Queja', 'Reclamo', 'Devolución', 'Garantía', 'Sugerencia'])->and($before['authority']['name'])->toBe('Superintendencia de Industria y Comercio');
    $page = (string) parse_url($before['url'], PHP_URL_PATH);
    $this->get($page)->assertNotFound();

    $after = $this->actingAs($this->owner)->patchJson(cfsApi($this), ['on' => true, 'title' => '  ¿Algo salió mal?  ', 'intro' => ''])->assertOk()->json();
    expect($after['settings'])->toBe(['on' => true, 'title' => '¿Algo salió mal?', 'intro' => null, 'index' => false, 'chat' => false]);
    $this->get($page)->assertOk()->assertSee('¿Algo salió mal?');
    expect(DB::table('audit_logs')->where('action', 'support_case.form_updated')->value('user_id'))->toBe($this->owner->id);

    // Solo lo que cambia: el título sigue, y lo que guardó la pantalla de los casos también.
    casSettings($this, ['kinds' => ['claim' => ['days' => 5]]]);
    $this->patchJson(cfsApi($this), ['index' => true])->assertOk()->assertJsonPath('settings.title', '¿Algo salió mal?')->assertJsonPath('settings.on', true);
    expect(CaseSettings::for($this->ws->refresh())['kinds']['claim']['days'])->toBe(5);
    $this->patchJson(cfsApi($this), ['title' => str_repeat('a', 81), 'on' => 'quizá'])->assertUnprocessable()->assertJsonValidationErrors(['title', 'on']);
});

it('lo ajusta quien administra: ni un asesor ni alguien de mercadeo', function (WorkspaceRole $role) {
    $this->actingAs($this->addMember($this->ws, $role, twoFactor: true))->getJson(cfsApi($this))->assertForbidden();
    $this->patchJson(cfsApi($this), ['on' => true])->assertForbidden();
    $this->postJson(cfsApi($this, '/preview'), ['title' => 'x'])->assertForbidden();
    $this->postJson(cfsApi($this, '/template'))->assertForbidden();
    expect(CaseForm::for($this->ws->refresh())['on'])->toBeFalse();
})->with([WorkspaceRole::Agent, WorkspaceRole::Marketing, WorkspaceRole::Viewer]);

it('se ve cómo queda, el formulario y un caso de ejemplo, antes de prenderlo y sin guardar nada', function () {
    $see = $this->actingAs($this->owner)->postJson(cfsApi($this, '/preview'), ['title' => 'Cuéntanos qué pasó', 'intro' => 'Leemos todo.'])->assertOk()->json();
    $form = $this->get($see['url'])->assertOk()->assertSee('Cuéntanos qué pasó')->assertSee('Leemos todo.');
    expect($form->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'self'");
    $this->get($see['sample_url'])->assertOk()->assertSee('Caso 1042');
    expect(CaseForm::for($this->ws->refresh()))->toBe(CaseForm::defaults())->and(cfoCases($this))->toBe([]);
    $this->get((string) preg_replace('/vista=.*/', 'vista='.str_repeat('a', 32), $see['url']))->assertNotFound();
    $this->postJson(cfsApi($this, '/preview'), ['intro' => str_repeat('a', 501)])->assertUnprocessable();
});

it('dice por dónde le llegan las novedades al cliente y qué falta', function () {
    config(['mail.default' => 'log']);
    expect(cfsGet($this)['news'])->toBe(['whatsapp' => ['status' => 'missing', 'number' => '+57 300 0000000', 'template' => null, 'reason' => null, 'advice' => null], 'email' => ['status' => 'own', 'from' => 'hola@tienda.co']]);

    casIn($this, fn () => $this->wa->forceFill(['provider' => 'imagina_whats'])->save());
    casIn($this, fn () => $this->email->forceFill(['status' => 'disconnected'])->save());
    expect(cfsGet($this)['news'])->toBe(['whatsapp' => ['status' => 'unofficial', 'number' => '+57 300 0000000', 'template' => null, 'reason' => null, 'advice' => null], 'email' => ['status' => 'none', 'from' => null]]);

    casIn($this, fn () => $this->wa->forceFill(['status' => 'disconnected'])->save());
    config(['mail.default' => 'smtp', 'mail.from.address' => 'avisos@growth.test']);
    expect(cfsGet($this)['news'])->toBe(['whatsapp' => ['status' => 'none', 'number' => null, 'template' => null, 'reason' => null, 'advice' => null], 'email' => ['status' => 'platform', 'from' => 'avisos@growth.test']]);
});

it('manda «Novedad de tu caso» a aprobar una sola vez y la deja lista para avisar', function () {
    cfsMeta();
    $news = $this->actingAs($this->owner)->postJson(cfsApi($this, '/template'))->assertOk()->json('news.whatsapp');
    $template = casIn($this, fn () => Template::query()->where('library_key', 'wa_case_update')->sole());
    expect($news['status'])->toBe('pending')->and($news['template'])->toBe(['id' => $template->publicId(), 'name' => $template->name])
        ->and(CaseSettings::for($this->ws->refresh())['template'])->toBe($template->publicId())->and(DB::table('audit_logs')->where('action', 'wa_template.submitted')->count())->toBe(1);
    $this->postJson(cfsApi($this, '/template'))->assertOk()->assertJsonPath('news.whatsapp.status', 'pending');
    expect(cfsSent())->toBe(1)->and(casIn($this, fn () => Template::query()->count()))->toBe(1);

    $wa = casIn($this, fn () => WaTemplate::query()->sole());
    $wa->forceFill(['status' => 'APPROVED'])->save();
    expect(cfsGet($this)['news']['whatsapp'])->toMatchArray(['status' => 'approved', 'reason' => null]);
    $wa->forceFill(['status' => 'REJECTED', 'rejected_reason' => 'INVALID_FORMAT'])->save();
    expect(cfsGet($this)['news']['whatsapp'])->toMatchArray(['status' => 'rejected', 'reason' => 'el formato no es válido'])->and(cfsGet($this)['news']['whatsapp']['advice'])->toStartWith('Revisa que no empiece');

    // La borraron en Plantillas: vuelve a pedirse.
    casIn($this, fn () => $template->delete());
    expect(cfsGet($this)['news']['whatsapp'])->toMatchArray(['status' => 'missing', 'template' => null]);
});

it('si Meta no la recibe lo dice con el motivo, y no la elige hasta que la tenga', function () {
    cfsMeta(error: 'Template name already exists');
    $this->actingAs($this->owner)->postJson(cfsApi($this, '/template'))->assertUnprocessable()->assertJsonValidationErrors(['template' => 'Template name already exists']);
    expect(CaseSettings::for($this->ws->refresh())['template'])->toBeNull()->and(cfsGet($this)['news']['whatsapp']['status'])->toBe('missing');
});

it('con un WhatsApp que no pasa por Meta no hay nada que aprobar, y sin ninguno dice dónde conectarlo', function () {
    Http::fake();
    casIn($this, fn () => $this->wa->forceFill(['provider' => 'imagina_whats'])->save());
    $this->actingAs($this->owner)->postJson(cfsApi($this, '/template'))->assertOk()->assertJsonPath('news.whatsapp.status', 'unofficial');
    casIn($this, fn () => $this->wa->forceFill(['status' => 'disconnected'])->save());
    $this->postJson(cfsApi($this, '/template'))->assertUnprocessable()->assertJsonValidationErrors(['template' => 'Conexiones']);
    expect(cfsSent())->toBe(0)->and(casIn($this, fn () => Template::query()->count()))->toBe(0);
});

it('el enlace al pie del chat de la web sale solo con el formulario y el enlace prendidos', function () {
    $widget = cfsChat($this);
    $link = fn (): array => array_intersect_key(casIn($this, fn () => app(PublicWidgetConfig::class)->chat($this->ws->refresh(), $widget)), ['cases_url' => 1, 'cases_label' => 1]);
    expect($link())->toBe([]);
    cfoOn($this);
    expect($link())->toBe([]);
    cfoOn($this, ['chat' => true]);
    expect($link())->toBe(['cases_url' => CaseForm::url($this->ws->refresh()), 'cases_label' => 'Peticiones, quejas y reclamos']);
    CaseForm::save($this->ws, ['on' => false]);
    expect($link())->toBe([]);
});

it('dice si el chat de la web está prendido y qué sitios tienen que actualizar el plugin para que salga el enlace', function () {
    expect(cfsGet($this)['chat'])->toMatchArray(['live' => false]);
    cfsChat($this);
    casIn($this, fn () => Site::query()->where('host', 'tienda.test')->sole()->forceFill(['plugin_version' => '0.1.30', 'name' => 'Mi tienda'])->save());
    expect(cfsGet($this)['chat'])->toBe(['live' => true, 'plugin' => '0.1.32', 'old_sites' => ['Mi tienda']]);
    casIn($this, fn () => Site::query()->where('host', 'tienda.test')->sole()->forceFill(['plugin_version' => '0.1.32'])->save());
    expect(cfsGet($this)['chat']['old_sites'])->toBe([]);
});

it('dice si la web del negocio ya puede poner el formulario con un bloque o un código', function () {
    casIn($this, fn () => Site::query()->where('host', 'tienda.test')->sole()->forceFill(['plugin_version' => '0.1.31'])->save());
    expect(cfsGet($this)['site'])->toMatchArray(['plugin' => '0.1.31', 'ready' => false, 'needs' => '0.1.32']);
    casIn($this, fn () => Site::query()->where('host', 'tienda.test')->sole()->forceFill(['plugin_version' => '0.1.32'])->save());
    expect(cfsGet($this)['site'])->toMatchArray(['ready' => true]);
    casIn($this, fn () => Site::query()->where('host', 'tienda.test')->sole()->forceFill(['status' => Site::STATUS_DISCONNECTED])->save());
    expect(cfsGet($this)['site'])->toBeNull();
});
