<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\WebChat\Verify\CheckTemplate;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Money\ExchangeRates;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/Support/WebChatCheckFixtures.php';

/*
 * «Comprobar quién es» en la configuración del chat de la web (0.90.0, docs/diseno/conexiones-abiertas.md §6): por dónde puede salir el
 * código hoy, qué falta para el otro camino, cuánto cobra Meta por cada uno y qué acciones propias también lo esperan.
 */
beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    checkSetUp($this);
});

/** @return array<string, mixed> lo que recibe la pantalla */
function checkOptions($test): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/onsite/options")->assertOk()->json('web_chat.check');
}

function checkNumber($test, array $attrs = []): ChannelAccount
{
    return ($test->in)(fn () => ChannelAccount::query()->create($attrs + ['workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp',
        'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => '1111', 'identity' => '+57 300 0000000',
        'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-token-de-prueba']]));
}

function checkCreates($test, array $body = []): TestResponse
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/wa-templates/check-code", $body);
}

/** Lo que se le mandó a Meta, en orden. */
function checkToMeta(): array
{
    return collect(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'graph.test')))->map(fn ($pair) => [$pair[0]->method(), $pair[0]->url(), $pair[0]->data()])->values()->all();
}

it('dice que el correo ya sirve y desde cuál sale, y que falta un número oficial para el WhatsApp', function () {
    expect(checkOptions($this))->toMatchArray([
        'plugin' => '0.1.31',
        'email' => ['ready' => true, 'from' => 'Casa Lila <avisos@growth.test>'],
        'whatsapp' => ['state' => 'none', 'account' => null, 'number' => null, 'reason' => null, 'cost' => null],
        'actions' => [],
        'minutes' => 10,
        'hours' => 24,
    ]);

    // Con el correo del negocio conectado, sale desde ese.
    ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'email', 'provider' => 'smtp', 'display_name' => 'Correo', 'status' => 'active', 'is_default' => true,
        'external_id' => 'hola@casalila.co', 'identity' => 'hola@casalila.co', 'config' => ['host' => 'smtp.casalila.co', 'from_email' => 'hola@casalila.co']]));
    expect(checkOptions($this)['email'])->toBe(['ready' => true, 'from' => 'hola@casalila.co']);
});

it('sin correo conectado ni el de la plataforma, lo dice', function () {
    config(['mail.default' => 'log']);
    expect(checkOptions($this)['email'])->toBe(['ready' => false, 'from' => null]);
});

it('con un número oficial, crea el mensaje en Meta con un clic, queda en revisión y al aprobarse ya sirve', function () {
    Http::fake(['graph.test/*' => Http::response(['id' => '9001', 'status' => 'PENDING', 'category' => 'AUTHENTICATION'])]);
    $wa = checkNumber($this);
    // Un número no oficial no manda códigos: no cuenta.
    checkNumber($this, ['provider' => 'zender', 'is_default' => false, 'external_id' => 'z1', 'identity' => '+57 311 0000000', 'config' => []]);
    expect(checkOptions($this)['whatsapp'])->toMatchArray(['state' => 'missing', 'account' => $wa->publicId(), 'number' => '+57 300 0000000'])->and(checkToMeta())->toBe([]);

    checkCreates($this, ['account' => $wa->publicId()])->assertCreated()->assertJsonPath('data.state', 'pending')->assertJsonPath('data.number', '+57 300 0000000');
    expect(checkOptions($this)['whatsapp']['state'])->toBe('pending')
        ->and(checkToMeta())->toHaveCount(1)->and(checkToMeta()[0][1])->toEndWith('/2222/message_templates')->and(checkToMeta()[0][2]['category'])->toBe('AUTHENTICATION');
    ($this->in)(function () {
        $template = WaTemplate::query()->sole();
        $log = AuditLog::query()->where('action', 'wa_template.submitted')->sole();
        expect($log->subject_id)->toBe($template->id)->and($log->user_id)->toBe($this->owner->id)->and($template->name)->toBe('codigo_de_comprobacion');
    });

    // Dos clics no la mandan dos veces.
    checkCreates($this)->assertOk()->assertJsonPath('data.state', 'pending');
    expect(checkToMeta())->toHaveCount(1);

    ($this->in)(fn () => WaTemplate::query()->update(['status' => 'APPROVED']));
    expect(checkOptions($this)['whatsapp']['state'])->toBe('ready');
});

it('si Meta la rechazó, dice por qué y se vuelve a mandar la misma; si la deshabilitó, se manda otra', function () {
    Http::fake(['graph.test/*/9001' => Http::response(['success' => true]), 'graph.test/*' => Http::response(['id' => '9001', 'status' => 'PENDING'])]);
    checkNumber($this);
    checkCreates($this)->assertCreated();
    ($this->in)(fn () => WaTemplate::query()->update(['status' => 'REJECTED', 'rejected_reason' => 'INCORRECT_CATEGORY']));
    $now = checkOptions($this)['whatsapp'];
    expect($now['state'])->toBe('rejected')->and($now['reason'])->toBe('la categoría no corresponde al contenido');

    checkCreates($this)->assertOk()->assertJsonPath('data.state', 'pending')->assertJsonPath('data.reason', null);
    expect(checkToMeta())->toHaveCount(2)->and(checkToMeta()[1][1])->toEndWith('/9001')->and(array_keys(checkToMeta()[1][2]))->toBe(['components']);

    // Deshabilitada no se puede cambiar ni repetir el nombre: sale con otro.
    ($this->in)(fn () => WaTemplate::query()->update(['status' => 'DISABLED']));
    expect(checkOptions($this)['whatsapp']['state'])->toBe('missing');
    checkCreates($this)->assertCreated()->assertJsonPath('data.state', 'pending');
    expect(checkToMeta()[2][2]['name'])->toBe('codigo_de_comprobacion_2')->and(($this->in)(fn () => WaTemplate::query()->count()))->toBe(2);
    ($this->in)(function () {
        WaTemplate::query()->where('name', 'codigo_de_comprobacion_2')->update(['status' => 'APPROVED']);
        expect(CheckTemplate::ready($this->ws->fresh())['template']->name)->toBe('codigo_de_comprobacion_2');
    });
});

it('si Meta no la recibe, dice por qué y no queda a medias', function () {
    Http::fake(['graph.test/*' => Http::response(['error' => ['message' => 'No disponible para esta cuenta.', 'code' => 100]], 400)]);
    checkNumber($this);
    checkCreates($this)->assertStatus(422)->assertJsonValidationErrors(['template']);
    expect(($this->in)(fn () => WaTemplate::query()->count()))->toBe(0)->and(checkOptions($this)['whatsapp']['state'])->toBe('missing');
});

it('sin un número oficial no hay qué crear, y solo lo hace quien administra lo que se envía', function () {
    Http::fake();
    checkCreates($this)->assertStatus(422);
    $wa = checkNumber($this);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->postJson("{$this->api}/wa-templates/check-code", ['account' => $wa->publicId()])->assertForbidden();
    expect(checkToMeta())->toBe([]);
});

it('dice cuánto cobra Meta por cada código, en la moneda del negocio si hay tasa de cambio', function () {
    checkNumber($this);
    // La tarifa que rige en la fecha de la prueba (2027): Colombia, autenticación.
    expect(checkOptions($this)['whatsapp']['cost'])->toMatchArray(['usd' => 0.002, 'local' => null, 'currency' => $this->ws->currency, 'country' => 'CO']);
    ExchangeRates::store(now()->toDateString(), ['COP' => 4000.0], 'open.er-api.com');
    expect((float) checkOptions($this)['whatsapp']['cost']['local'])->toBe(8.0);
});

it('lista las acciones propias y cuáles esperan el código siempre', function () {
    $make = fn (string $key, string $name, string $kind, string $url, array $extra = []) => AgentAction::query()->create($extra + ['workspace_id' => $this->ws->id, 'key' => $key, 'name' => $name, 'kind' => $kind,
        'when' => 'Cuando lo pida.', 'fields' => [], 'request' => ['method' => 'GET', 'url' => $url, 'headers' => [], 'body' => null], 'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0]);
    ($this->in)(function () use ($make) {
        $make('mi_plan', 'Consultar el plan', 'read', 'https://erp.test/planes?correo={{contacto.correo}}');
        $make('cancelar_plan', 'Cancelar el plan', 'write', 'https://erp.test/cancelar');
        $make('horarios', 'Ver los horarios de clase', 'read', 'https://erp.test/horarios', ['status' => 'paused']);
        $make('a_medias', 'Una sin terminar', 'read', 'https://erp.test/x', ['status' => 'draft']);
    });
    expect(checkOptions($this)['actions'])->toBe([
        ['key' => 'cancelar_plan', 'name' => 'Cancelar el plan', 'kind' => 'write', 'always' => false],
        ['key' => 'mi_plan', 'name' => 'Consultar el plan', 'kind' => 'read', 'always' => true],
        ['key' => 'horarios', 'name' => 'Ver los horarios de clase', 'kind' => 'read', 'always' => false],
    ]);
});

it('avisa qué webs tienen una versión del plugin que todavía no muestra la tarjeta', function () {
    $this->site->forceFill(['plugin_version' => '0.1.30'])->save();
    expect(array_column(checkOptions($this)['old_sites'], 'id'))->toBe([$this->site->publicId()]);
    $this->site->forceFill(['plugin_version' => '0.1.31'])->save();
    expect(checkOptions($this)['old_sites'])->toBe([]);
});
