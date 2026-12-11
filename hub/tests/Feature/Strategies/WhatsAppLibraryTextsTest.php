<?php

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * Los textos de WhatsApp de la biblioteca para las automatizaciones prediseñadas (0.28.0, revisión M1): al prender una
 * estrategia con el número oficial se envían a revisión de Meta y la automatización espera; cuando Meta los aprueba se
 * activa sola, y si rechaza uno queda en pausa con el motivo en palabras. Con un WhatsApp no oficial no hay revisión.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));
    // Un negocio solo con WhatsApp: sin correo.
    $this->strategyWorld(channels: []);
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
});

/** Lo que se le pidió a Meta y a Imagina Whats (sin las consultas a ClickHouse, que también van por HTTP). */
function waTextsRequests(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->filter(fn (HttpRequest $r) => str_contains($r->url(), 'graph.test') || str_contains($r->url(), 'whats'))->values()->all();
}

/**
 * El número oficial con la conexión con Meta completa. Meta deja en revisión todo lo que recibe y, al leer las
 * plantillas, responde las de `$test->metaList` (la sincronización de cada hora).
 */
function waTextsOfficial($test, ?Workspace $ws = null): ChannelAccount
{
    $ws ??= $test->ws;
    $test->metaList = [];
    Http::fake([
        'graph.test/*' => function (HttpRequest $request) use ($test) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/message_templates')) {
                return Http::response(['id' => (string) random_int(1000, 999999), 'status' => 'PENDING', 'category' => $request['category'] ?? 'MARKETING']);
            }

            return Http::response(['data' => $test->metaList]);
        },
    ]);

    return app(CurrentWorkspace::class)->run($ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Ventas', 'status' => 'active',
        'is_default' => true, 'external_id' => '1111', 'identity' => '+573001234567',
        'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'token-de-prueba'],
    ]));
}

function waTextsCartFlow($test): Flow
{
    return $test->inWs(fn () => Flow::query()->where('template_key', 'abandoned_cart')->firstOrFail());
}

/** Meta responde por los textos del negocio: todos quedan en ese estado (el evento de la plantilla revisa el flujo). */
function waTextsMetaDecides($test, string $status, ?string $reason = null): void
{
    $test->inWs(fn () => WaTemplate::query()->get()->each(fn (WaTemplate $t) => $t->forceFill(['status' => $status, 'rejected_reason' => $reason])->save()));
}

function waTextsStatus($test, string $key): string
{
    return (string) $test->actingAs($test->owner)->getJson($test->strategies("/{$key}"))->assertOk()->json('status');
}

it('con el número oficial, prender «Recupera carritos» envía los textos a Meta, espera y se activa sola cuando los aprueba', function () {
    waTextsOfficial($this);
    $detail = $this->actingAs($this->owner)->getJson($this->strategies('/abandoned_cart'))->assertOk()->json();
    // Los textos salen de la biblioteca: no falta nada para prenderla.
    expect(collect($detail['requirements'])->firstWhere('key', 'wa_templates')['met'])->toBeTrue()->and($detail['status'])->toBe('available');

    $res = $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk()->json();
    expect($res['status'])->toBe('waiting');
    $flow = waTextsCartFlow($this);
    expect($flow->status)->toBe(Flow::DRAFT)->and($flow->waiting_since)->not->toBeNull()->and($flow->waiting_reason)->toBeNull();

    // Se enviaron a Meta con su nombre legible de la biblioteca, su categoría y el pie de baja del marketing.
    $sent = collect(waTextsRequests())->filter(fn (HttpRequest $r) => $r->method() === 'POST')->values();
    expect($sent)->toHaveCount(2)
        ->and($sent->map(fn (HttpRequest $r) => $r['name'])->sort()->values()->all())->toBe(['igr_abandoned_cart_1', 'igr_abandoned_cart_coupon'])
        ->and(collect($sent[0]['components'])->firstWhere('type', 'FOOTER')['text'] ?? '')->toContain('BAJA');
    $names = $this->inWs(fn () => Template::query()->where('channel', 'whatsapp')->pluck('name')->all());
    expect($names)->toContain('Carrito abandonado · recordatorio por WhatsApp');

    // Meta aprueba: la automatización se activa sola, con sus pasos de WhatsApp.
    waTextsMetaDecides($this, 'APPROVED');
    $flow = waTextsCartFlow($this);
    expect($flow->status)->toBe(Flow::ACTIVE)->and($flow->waiting_since)->toBeNull()
        ->and(waTextsStatus($this, 'abandoned_cart'))->toBe('active');
    $graph = $this->inWs(fn () => FlowVersion::query()->whereKey($flow->current_version_id)->value('graph'));
    expect(collect($graph['nodes'])->pluck('type')->all())->toContain('send_whatsapp');
    expect($this->inWs(fn () => DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'flow.activated_after_approval')->count()))->toBe(1);
});

it('si Meta rechaza un texto, la automatización sigue en pausa con el motivo en palabras', function () {
    waTextsOfficial($this);
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    waTextsMetaDecides($this, 'REJECTED', 'INVALID_FORMAT');

    $flow = waTextsCartFlow($this);
    expect($flow->status)->toBe(Flow::DRAFT)->and($flow->waiting_reason)->toContain('Meta rechazó')->not->toContain('INVALID_FORMAT')
        ->and(waTextsStatus($this, 'abandoned_cart'))->toBe('attention');
});

it('pausar la estrategia que espera a Meta: ya no se activa sola', function () {
    waTextsOfficial($this);
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/pause'))->assertOk();
    expect(waTextsCartFlow($this)->waiting_since)->toBeNull();

    waTextsMetaDecides($this, 'APPROVED');
    expect(waTextsCartFlow($this)->status)->toBe(Flow::DRAFT);
});

it('cada hora vuelve a preguntar a Meta por los textos en revisión y activa las que quedaron aprobadas', function () {
    waTextsOfficial($this);
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    $pending = $this->inWs(fn () => WaTemplate::query()->get(['name', 'language', 'category', 'meta_template_id'])->all());
    $this->metaList = array_map(fn (WaTemplate $t) => [
        'id' => $t->meta_template_id, 'name' => $t->name, 'language' => $t->language, 'category' => $t->category, 'status' => 'APPROVED', 'components' => [],
    ], $pending);

    $this->artisan('igr:flows:waiting')->assertSuccessful();
    expect(waTextsCartFlow($this)->status)->toBe(Flow::ACTIVE);
});

it('lo que Meta aprueba en un negocio no activa lo que espera otro', function () {
    waTextsOfficial($this);
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    $mine = waTextsCartFlow($this);

    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other, 'Otro');
    $otherWs->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    [$otherSite] = $this->connectedSite($otherWs, 'otra.co');
    DB::table('sites')->where('id', $otherSite->id)->update(['backfill_state' => json_encode(['status' => 'completed', 'entities' => []])]);
    $otherAccount = waTextsOfficial($this, $otherWs);
    DB::table('channel_accounts')->where('id', $otherAccount->id)->update(['external_id' => '9999']);
    $this->actingAs($other)->postJson("/api/w/{$otherWs->publicId()}/strategies/abandoned_cart/activate")->assertOk();

    waTextsMetaDecides($this, 'APPROVED');
    $theirs = app(CurrentWorkspace::class)->run($otherWs, fn () => Flow::query()->where('template_key', 'abandoned_cart')->firstOrFail());
    expect(waTextsCartFlow($this)->status)->toBe(Flow::ACTIVE)->and($mine->workspace_id)->toBe($this->ws->id)
        ->and($theirs->status)->toBe(Flow::DRAFT)->and($theirs->waiting_since)->not->toBeNull();
});

function waTextsImaginaWhats($test): void
{
    Http::fake();
    $test->inWs(fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active',
        'is_default' => true, 'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave', 'wa_account_id' => '7'],
    ]));
}

it('solo con Imagina Whats y sin correo, «Recupera carritos» no se deja prender y dice por qué (marketing, cumplimiento §5.2)', function () {
    waTextsImaginaWhats($this);
    $detail = $this->actingAs($this->owner)->getJson($this->strategies('/abandoned_cart'))->assertOk()->json();
    $official = collect($detail['requirements'])->firstWhere('key', 'wa_official');
    expect($official)->toMatchArray(['met' => false, 'required' => true, 'action' => 'Conectar número oficial', 'to' => 'conexiones?tarjeta=whatsapp'])
        ->and($official['hint'])->toContain('Los recordatorios por WhatsApp necesitan un número oficial; con Imagina Whats solo salen respuestas del chat y avisos de pedidos')
        ->and(collect($detail['preview']['messages'])->where('channel', 'whatsapp')->pluck('blocked')->unique()->values()->all())->toBe(['unofficial']);

    $res = $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertStatus(422)->json();
    expect(collect($res['requirements'])->pluck('key')->all())->toContain('wa_official')
        ->and($this->inWs(fn () => Flow::query()->where('template_key', 'abandoned_cart')->count()))->toBe(0)
        ->and($this->inWs(fn () => WaTemplate::query()->count()))->toBe(0);
    expect(waTextsRequests())->toBe([]);
});

it('con Imagina Whats y correo, «Recupera carritos» se prende por correo y los recordatorios de WhatsApp quedan marcados «No sale por Imagina Whats»', function () {
    waTextsImaginaWhats($this);
    $this->channel('email');
    $detail = $this->actingAs($this->owner)->getJson($this->strategies('/abandoned_cart'))->assertOk()->json();
    $official = collect($detail['requirements'])->firstWhere('key', 'wa_official');
    expect($official)->toMatchArray(['met' => false, 'required' => false, 'action' => 'Conectar número oficial'])
        ->and($official['hint'])->toContain('salen por correo')->toContain('Carrito abandonado · recordatorio por WhatsApp');
    $preview = collect($detail['preview']['messages']);
    expect($preview->first())->toMatchArray(['channel' => 'whatsapp', 'blocked' => 'unofficial'])
        ->and($preview->pluck('channel')->all())->toContain('email');

    expect($this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk()->json('status'))->toBe('active');
    $flow = waTextsCartFlow($this);
    $graph = $this->inWs(fn () => FlowVersion::query()->whereKey($flow->current_version_id)->value('graph'));
    $types = collect($graph['nodes'])->pluck('type');
    expect($flow->status)->toBe(Flow::ACTIVE)
        ->and($types->all())->not->toContain('send_whatsapp')
        ->and($types->filter(fn ($t) => $t === 'send_email')->count())->toBe(2)
        // Sin pasos de WhatsApp de marketing no hace falta instalar sus textos.
        ->and($this->inWs(fn () => WaTemplate::query()->count()))->toBe(0);
    expect(waTextsRequests())->toBe([]);
});

it('los avisos de utilidad sí salen por Imagina Whats: la confirmación de contraentrega se prende con WhatsApp en un paso', function () {
    waTextsImaginaWhats($this);
    $this->channel('email'); // los avisos al equipo de este flujo van por correo
    $detail = $this->actingAs($this->owner)->getJson($this->strategies('/cod_confirm'))->assertOk()->json();
    expect(collect($detail['requirements'])->pluck('key')->all())->not->toContain('wa_official');

    $res = $this->actingAs($this->owner)->postJson($this->strategies('/cod_confirm/activate'))->assertOk()->json();
    $flow = $this->inWs(fn () => Flow::query()->where('template_key', 'cod_confirm')->firstOrFail());
    $graph = $this->inWs(fn () => FlowVersion::query()->whereKey($flow->current_version_id)->value('graph'));
    expect($res['status'])->toBe('active')->and($flow->status)->toBe(Flow::ACTIVE)
        ->and(collect($graph['nodes'])->pluck('type')->all())->toContain('send_whatsapp')
        // El texto queda listo en ese número: sin revisión que esperar y sin llamar a Meta.
        ->and($this->inWs(fn () => WaTemplate::query()->pluck('status')->unique()->all()))->toBe(['APPROVED']);
    expect(waTextsRequests())->toBe([]);
});
