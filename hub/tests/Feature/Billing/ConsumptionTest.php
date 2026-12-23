<?php

use App\Domain\Billing\Consumption\ConsumptionReport;
use App\Domain\Billing\Platform\PlatformAiUsage;
use App\Domain\Intelligence\Ai\Data\AiUsage;
use App\Domain\Intelligence\Ai\Support\AiActor;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * «Consumo» (0.40.0, modulos.md M21): la IA del mes por función, modelo y persona (con lo automático) frente al tope, y
 * lo que cobran los proveedores de los mensajes (WhatsApp por tipo y por número, sin los ecos de la app), con la
 * proyección al cierre y los meses anteriores.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 15:00', 'UTC'));
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-prueba']);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
    $this->marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->url = "/api/w/{$this->ws->publicId()}/consumption";
    DB::table('fx_rates')->insert(['date' => '2026-11-01', 'base' => 'USD', 'quote' => 'COP', 'rate' => 4000, 'source' => 'open.er-api.com', 'fetched_at' => now()]);
});

function spend(string $ws, string $feature, float $usd, int $requests = 1, string $model = 'claude-sonnet-5-5'): void
{
    app(AiMeter::class)->record($ws, $feature, $model, new AiUsage(1000 * $requests, 200 * $requests, 50 * $requests, 0, $usd, $requests));
}

function consumptionMessage(string $workspaceId, array $attrs): void
{
    DB::table('messages')->insert(array_replace([
        'id' => (string) Str::ulid(), 'workspace_id' => $workspaceId, 'contact_id' => (string) Str::ulid(), 'channel' => 'whatsapp', 'direction' => 'out',
        'kind' => 'marketing', 'source_type' => 'flow', 'status' => 'delivered', 'sent_at' => now(), 'delivered_at' => now(),
        'cost_estimated' => 0.0125, 'cost_currency' => 'USD', 'created_at' => now()->subHour(), 'updated_at' => now(),
    ], $attrs));
}

it('anota la IA de quien la pidió con la sesión abierta y deja lo automático sin persona', function () {
    // Sin sesión (un trabajo en cola): solo el total.
    spend($this->ws->id, 'sales_agent', 0.5, 3);
    expect(DB::table('ai_usage_users')->count())->toBe(0);

    // Con la sesión de una persona: el total y su parte.
    Auth::setUser($this->marketing);
    spend($this->ws->id, 'copilot', 0.2);
    spend($this->ws->id, 'copilot', 0.1);
    $row = DB::table('ai_usage_users')->where('user_id', $this->marketing->id)->first();
    expect((int) $row->requests)->toBe(2)->and((float) $row->cost_usd)->toEqualWithDelta(0.3, 1e-6)
        ->and((int) $row->tokens_in)->toBe(2000)->and($row->feature)->toBe('copilot');

    // A mano: un trabajo a nombre de alguien, o lo automático aunque haya sesión.
    AiActor::as($this->owner->id, fn () => spend($this->ws->id, 'content', 0.05));
    AiActor::as(null, fn () => spend($this->ws->id, 'sales_agent', 0.05));
    expect(DB::table('ai_usage_users')->where('user_id', $this->owner->id)->value('cost_usd'))->toEqual('0.050000')
        ->and(DB::table('ai_usage_users')->sum('requests'))->toEqual(3)
        ->and(AiActor::current())->toBe($this->marketing->id);
    Auth::forgetUser();
});

it('da la IA del mes por función, modelo y persona, con lo automático, el tope y la proyección', function () {
    spend($this->ws->id, 'sales_agent', 1.5, 30);                        // automático
    spend($this->ws->id, 'inbound_classifier', 0.1, 40, 'claude-haiku-5-5');
    AiActor::as($this->owner->id, fn () => spend($this->ws->id, 'ask_data', 0.6, 2));
    AiActor::as($this->marketing->id, fn () => spend($this->ws->id, 'copilot', 0.8, 4));
    // El mes pasado no cuenta en este mes.
    DB::table('ai_usage')->insert(['workspace_id' => $this->ws->id, 'date' => '2026-10-20', 'feature' => 'copilot', 'model' => 'm', 'requests' => 1, 'cost_usd' => 9]);

    $data = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json();
    expect($data['month'])->toBe('2026-11')->and($data['current'])->toBeTrue()
        ->and($data['days'])->toBe(['elapsed' => 10, 'ran' => 9.4167, 'total' => 30])
        ->and($data['months'])->toHaveCount(12)->and($data['months'][0])->toBe('2026-11')->and($data['months'][11])->toBe('2025-12');
    $ai = $data['ai'];
    expect($ai['spent_usd'])->toEqual(3.0)->and($ai['spent_local'])->toEqual(12000.0)
        ->and($ai['requests'])->toBe(76)
        ->and(collect($ai['features'])->pluck('feature')->all())->toBe(['sales_agent', 'copilot', 'ask_data', 'inbound_classifier'])
        ->and(collect($ai['models'])->pluck('model')->all())->toBe(['claude-sonnet-5-5', 'claude-haiku-5-5'])
        // Son las 10:00 del día 10: van 9 días y 10 horas. 3 ÷ 9,4167 × 30.
        ->and($ai['projected_usd'])->toEqual(9.56)->and($ai['projected_local'])->toEqual(38230.09)
        ->and($ai['budget_usd'])->toBeGreaterThan(0);
    // Las personas (el dueño ve a cada una) y lo automático = el total menos ellas.
    expect(collect($ai['people'])->map(fn ($p) => [$p['name'], $p['you'], $p['cost_usd']])->all())->toBe([
        [$this->marketing->name, false, 0.8],
        [$this->owner->name, true, 0.6],
    ])->and($ai['people'][0]['id'])->toStartWith('usr_')
        ->and($ai['automatic']['cost_usd'])->toEqual(1.6)->and($ai['automatic']['requests'])->toBe(70)
        ->and($ai['you']['cost_usd'])->toEqual(0.6)->and($ai['you']['features'][0]['feature'])->toBe('ask_data')
        ->and($ai['others'])->toBeNull();

    // Quien no administra el equipo ve lo suyo, lo de los demás junto y lo automático.
    $mine = $this->actingAs($this->marketing)->getJson($this->url)->assertOk()->json('ai');
    expect($mine['people'])->toBeNull()
        ->and($mine['you']['cost_usd'])->toEqual(0.8)
        ->and($mine['others']['cost_usd'])->toEqual(0.6)
        ->and($mine['automatic']['cost_usd'])->toEqual(1.6);

    // El día del tope, al ritmo que va: con un tope de 5 USD y 0,3 por día, el día 17.
    config(['igr-ai.monthly_budget_usd' => 5]);
    expect(ConsumptionReport::budgetDay(3.0, 5.0, 10, 30))->toBe(17)
        ->and(ConsumptionReport::budgetDay(3.0, 50.0, 10, 30))->toBeNull()
        ->and(ConsumptionReport::budgetDay(6.0, 5.0, 10, 30))->toBeNull();

    // Un mes cerrado no se proyecta; el de antes de los 12 meses vuelve al actual; uno mal escrito es 422.
    $closed = $this->actingAs($this->owner)->getJson("{$this->url}?month=2026-10")->assertOk()->json();
    expect($closed['current'])->toBeFalse()->and($closed['ai']['spent_usd'])->toEqual(9.0)->and($closed['ai']['projected_usd'])->toBeNull()
        ->and($closed['days'])->toBe(['elapsed' => 31, 'ran' => 31, 'total' => 31]);
    expect($this->actingAs($this->owner)->getJson("{$this->url}?month=2020-01")->json('month'))->toBe('2026-11');
    $this->actingAs($this->owner)->getJson("{$this->url}?month=noviembre")->assertStatus(422);
});

it('la proyección cuenta la parte de hoy que ya pasó, no el día entero (0.84.0)', function () {
    // El día 3 a las 8:00 en Colombia: van 2 días y un tercio. Contarlo como 3 dejaba la proyección un 22 % baja.
    $this->travelTo(CarbonImmutable::parse('2026-11-03 13:00', 'UTC'));
    Cache::flush();
    spend($this->ws->id, 'sales_agent', 2.8);
    $data = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json();
    expect($data['days']['elapsed'])->toBe(3)->and($data['days']['ran'])->toEqualWithDelta(2.3333, 0.0001)
        ->and($data['ai']['projected_usd'])->toEqual(36.0)->and($data['ai']['projected_local'])->toEqual(144000.0);

    // El día del tope sale con el mismo ritmo: a 1,2 USD por día, 11,5 USD se llenan el día 10; antes decía el 13.
    expect(ConsumptionReport::budgetDay(2.8, 11.5, 7 / 3, 30))->toBe(10)
        ->and(ConsumptionReport::budgetDay(2.8, 3.0, 7 / 3, 30))->toBeNull();                        // llega hoy mismo

    // Para la plataforma, igual (sus días van en UTC): a las 13:00 van 2 días y 13 horas.
    expect(app(PlatformAiUsage::class)->handle()['bill']['projected_usd'])->toEqual(round(2.8 / (2 + 13 / 24) * 30, 2));
});

it('da lo que cobra Meta por tipo y por número, sin los ecos de la app, con lo archivado y la proyección', function () {
    [$official, $unofficial] = app(CurrentWorkspace::class)->run($this->ws, fn () => [
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Ventas', 'status' => 'active', 'identity' => '+573000000000']),
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Soporte', 'status' => 'active']),
    ]);
    $id = $this->ws->id;
    consumptionMessage($id, ['channel_account_id' => $official->id]);                                                     // marketing 0,0125
    consumptionMessage($id, ['channel_account_id' => $official->id]);
    consumptionMessage($id, ['channel_account_id' => $official->id, 'kind' => 'utility', 'cost_estimated' => 0.0008]);
    consumptionMessage($id, ['channel_account_id' => $official->id, 'kind' => 'service', 'cost_estimated' => 0.0]);        // gratis
    consumptionMessage($id, ['channel_account_id' => $official->id, 'status' => 'sent', 'delivered_at' => null]);         // no entregado: no se cobra
    consumptionMessage($id, ['channel_account_id' => $official->id, 'source_type' => 'business_app', 'cost_estimated' => null]); // eco de la app
    consumptionMessage($id, ['channel_account_id' => $unofficial->id, 'kind' => 'service', 'cost_estimated' => 0.0]);     // Imagina Whats: sin Meta
    consumptionMessage($id, ['channel_account_id' => $official->id, 'created_at' => '2026-10-20 12:00:00']);              // otro mes
    consumptionMessage($id, ['channel' => 'email', 'channel_account_id' => null, 'status' => 'sent', 'delivered_at' => null, 'cost_estimated' => 0.0001]);
    // Lo archivado del mes (R14) suma por tipo.
    DB::table('message_archive_daily')->insert(['workspace_id' => $id, 'date' => '2026-11-02', 'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'marketing',
        'source_type' => 'campaign', 'flow_id' => '', 'campaign_id' => '', 'total' => 4, 'sent' => 4, 'delivered' => 4, 'cost_usd' => 0.05, 'created_at' => now(), 'updated_at' => now()]);

    $data = $this->actingAs($this->viewer)->getJson($this->url)->assertOk()->json();
    $wa = collect($data['channels'])->firstWhere('channel', 'whatsapp');
    // 2 × 0,0125 + 0,0008 + 0,05 (archivo) = 0,0758 USD × 4.000 = 303,2 COP.
    expect($wa['cost_usd'])->toEqualWithDelta(0.0758, 1e-6)->and($wa['cost'])->toEqualWithDelta(303.2, 0.01)
        ->and($wa['messages'])->toBe(9)                                                     // 2 + 1 + 1 + 1 (no oficial) + 4 archivados
        ->and($wa['projected'])->toEqualWithDelta(965.95, 0.01);                              // 303,2 ÷ 9,4167 × 30
    expect(collect($data['whatsapp']['by_kind'])->map(fn ($k) => [$k['kind'], $k['messages']])->all())->toBe([['marketing', 6], ['utility', 1], ['service', 2]]);
    $numbers = collect($data['whatsapp']['numbers']);
    expect($numbers->pluck('name')->all())->toBe(['Ventas', 'Soporte'])
        ->and($numbers[0])->toMatchArray(['official' => true, 'messages' => 4, 'identity' => '+57 300 0000000'])
        ->and($numbers[0]['cost_usd'])->toEqualWithDelta(0.0258, 1e-6)
        ->and($numbers[1])->toMatchArray(['official' => false, 'provider' => 'imagina_whats', 'messages' => 1, 'cost_usd' => 0])
        ->and($data['whatsapp'])->toMatchArray(['connected' => true, 'official' => true, 'unofficial' => true]);
    expect(collect($data['channels'])->firstWhere('channel', 'email'))->toMatchArray(['messages' => 1, 'cost_usd' => 0.0001]);
    // La historia: seis meses, el de octubre con su mensaje.
    expect($data['history'])->toHaveCount(6)->and(end($data['history'])['month'])->toBe('2026-11')
        ->and(collect($data['history'])->firstWhere('month', '2026-10')['messages_usd'])->toEqualWithDelta(0.0125, 1e-6)
        ->and($data['meta']['currency'])->toBe('COP');
});

it('pide ver tableros: un agente no entra', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson($this->url)->assertForbidden();
    $this->actingAs($this->viewer)->getJson($this->url)->assertOk()->assertJsonPath('ai.people', null);
});
