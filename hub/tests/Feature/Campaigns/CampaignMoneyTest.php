<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;

uses(CampaignFixtures::class);

/*
 * Dinero y respuestas en campañas y automatizaciones (M6 de la revisión de diciembre): ventas con la regla de
 * MoneyGenerated (la de Resultados), quiénes respondieron en su chat dentro de la ventana y lo que se vendió después ahí.
 */

function moneyId(): string
{
    return strtoupper((string) Str::ulid());
}

/** Un mensaje (saliente de la campaña o del flujo, o entrante del chat) en la base. */
function moneyMessage($test, Contact $contact, string $direction, string $at, array $cols = [], ?ChannelAccount $account = null): string
{
    $id = moneyId();
    DB::table('messages')->insert($cols + [
        'id' => $id, 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => ($account ?? $test->wa)->id,
        'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => $direction, 'kind' => $direction === 'out' ? 'marketing' : 'service',
        'source_type' => $direction === 'out' ? 'campaign' : 'inbox', 'status' => $direction === 'out' ? 'delivered' : 'received',
        'sent_at' => $direction === 'out' ? $at : null, 'created_at' => $at, 'updated_at' => $at,
    ]);
    // Como al enviar de verdad: el mensaje de una campaña es el de su destinatario.
    if ($direction === 'out' && isset($cols['campaign_id'])) {
        DB::table('campaign_recipients')->insert(['workspace_id' => $test->ws->id, 'campaign_id' => $cols['campaign_id'], 'contact_id' => $contact->id,
            'status' => 'sent', 'message_id' => $id, 'created_at' => $at, 'updated_at' => $at]);
    }

    return $id;
}

function moneyOrder($test, ?Contact $contact, float $total, string $paidAt, array $cols = []): string
{
    $id = moneyId();
    DB::table('orders')->insert($cols + [
        'id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => 'S1', 'external_id' => (string) random_int(1, 999_999_999), 'contact_id' => $contact?->id,
        'status' => 'processing', 'is_paid' => true, 'paid_at' => $paidAt, 'currency' => 'COP', 'total' => $total, 'total_ws' => $total,
        'created_at' => $paidAt, 'updated_at' => $paidAt,
    ]);

    return $id;
}

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 10:00:00', 'UTC'));
    $this->campaignWorkspace();
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->wa = $this->inWs(fn () => ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail());
    $this->otherWa = $this->inWs(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'Otro número', 'status' => 'active', 'is_default' => false]));
    $campaign = fn (string $name, string $started) => $this->inWs(fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => $name,
        'channel' => 'whatsapp', 'status' => 'sent', 'audience' => ['segments_include' => []], 'started_at' => $started, 'finished_at' => $started]));
    $this->dic = $campaign('Navidad', '2026-12-02 10:00:00');
    $this->nov = $campaign('Black Friday', '2026-11-10 10:00:00');
    $this->draft = $this->inWs(fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Borrador', 'channel' => 'whatsapp',
        'status' => 'draft', 'audience' => ['segments_include' => []]]));

    $ana = $this->contact('Ana');
    $beto = $this->contact('Beto');
    $caro = $this->contact('Caro');
    $dani = $this->contact('Dani');
    $eva = $this->contact('Eva');
    $sent = '2026-12-02 10:00:00';
    foreach ([$ana, $beto, $caro, $dani, $eva] as $c) {
        moneyMessage($this, $c, 'out', $sent, ['campaign_id' => $this->dic->id, 'source_type' => 'campaign']);
    }
    moneyMessage($this, $ana, 'out', '2026-11-10 10:00:00', ['campaign_id' => $this->nov->id]);

    // Respondieron: Ana (una hora después, dos veces: cuenta una) y Eva.
    moneyMessage($this, $ana, 'in', '2026-12-02 11:00:00');
    moneyMessage($this, $ana, 'in', '2026-12-02 11:05:00');
    moneyMessage($this, $eva, 'in', '2026-12-03 09:00:00');
    // No cuentan: Beto escribió antes del envío y seis días después (la ventana es de 5); Caro por otro número; Dani
    // en el historial importado de la app de WhatsApp Business.
    moneyMessage($this, $beto, 'in', '2026-12-02 09:00:00');
    moneyMessage($this, $beto, 'in', '2026-12-08 11:00:00');
    moneyMessage($this, $caro, 'in', '2026-12-02 12:00:00', [], $this->otherWa);
    moneyMessage($this, $dani, 'in', '2026-12-02 12:00:00', ['source_type' => 'history']);

    // Ventas de la campaña (la regla de Resultados): la de Eva por el enlace. No cuentan la de un afiliado ni la cancelada.
    moneyOrder($this, $eva, 100000, '2026-12-03 10:00:00', ['attributed_campaign_id' => $this->dic->id]);
    moneyOrder($this, $eva, 70000, '2026-12-03 10:00:00', ['attributed_campaign_id' => $this->dic->id, 'attributed_affiliate_id' => moneyId()]);
    moneyOrder($this, $eva, 90000, '2026-12-03 10:00:00', ['attributed_campaign_id' => $this->dic->id, 'status' => 'cancelled']);
    moneyOrder($this, $ana, 40000, '2026-11-12 10:00:00', ['attributed_campaign_id' => $this->nov->id]);
    // Ventas en el chat: Ana compró por un enlace que le mandó el equipo después de responder; la de antes no cuenta.
    $team = moneyMessage($this, $ana, 'out', '2026-12-02 11:10:00', ['source_type' => 'inbox', 'kind' => 'service']);
    moneyOrder($this, $ana, 50000, '2026-12-02 13:00:00', ['attributed_message_id' => $team]);
    $early = moneyMessage($this, $ana, 'out', '2026-11-30 11:10:00', ['source_type' => 'inbox', 'kind' => 'service']);
    moneyOrder($this, $ana, 30000, '2026-12-01 13:00:00', ['attributed_message_id' => $early]);
    $this->ana = $ana;
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('la lista de campañas trae ventas, respuestas y ventas en el chat de cada una, y el total del mes', function () {
    $res = $this->actingAs($this->owner)->getJson($this->api())->assertOk();
    $rows = collect($res->json('data'))->keyBy('name');

    expect($rows['Navidad']['money'])->toBe(['revenue' => '100000.00', 'orders' => 1, 'replied' => 2, 'chat_sales' => ['revenue' => '50000.00', 'orders' => 1]])
        ->and($rows['Black Friday']['money'])->toBe(['revenue' => '40000.00', 'orders' => 1, 'replied' => 0, 'chat_sales' => ['revenue' => '0.00', 'orders' => 0]])
        ->and($rows['Borrador']['money'])->toBeNull()
        ->and($res->json('meta.month'))->toBe(['from' => '2026-12-01', 'to' => '2026-12-31', 'revenue' => '100000.00', 'orders' => 1,
            'replied' => 2, 'chat_sales' => ['revenue' => '50000.00', 'orders' => 1]])
        ->and($res->json('meta.window_days'))->toBe(5);

    // El total del mes es el de Resultados (el módulo de campañas de MoneyGenerated).
    [$from, $to] = MoneyGenerated::month($this->ws);
    $module = app(MoneyGenerated::class)->bySource($this->ws, $from, $to)['modules']['campaigns'];
    expect($res->json('meta.month.revenue'))->toBe($module['revenue'])->and($res->json('meta.month.orders'))->toBe($module['orders']);
});

it('el reporte de la campaña trae las mismas cifras', function () {
    $report = $this->actingAs($this->owner)->getJson($this->api('/'.$this->dic->publicId().'/report'))->assertOk()->json('report');

    expect($report['revenue'])->toEqual(['orders' => 1, 'total' => 100000])
        ->and($report['replies'])->toBe(['replied' => 2, 'chat_sales' => ['revenue' => '50000.00', 'orders' => 1], 'window_days' => 5]);
});

it('forSources da lo mismo que bySource para el mes, por campaña y por flujo', function () {
    $flow = $this->inWs(fn () => Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Carrito', 'status' => 'active', 'trigger' => ['type' => 'manual']]));
    moneyOrder($this, $this->ana, 80000, '2026-12-04 10:00:00', ['attributed_flow_id' => $flow->id]);
    moneyOrder($this, $this->ana, 60000, '2026-12-04 10:00:00', ['attributed_flow_id' => $flow->id, 'attributed_campaign_id' => $this->dic->id]);
    moneyOrder($this, $this->ana, 10000, '2026-12-04 10:00:00', ['attributed_flow_id' => $flow->id, 'attributed_referral_id' => moneyId()]);
    [$from, $to] = MoneyGenerated::month($this->ws);
    $money = app(MoneyGenerated::class);
    $by = $money->bySource($this->ws, $from, $to);

    $sorted = function (array $a): array {
        ksort($a);

        return $a;
    };
    expect($sorted($money->forSources($this->ws, 'campaigns', [$this->dic->id, $this->nov->id], $from, $to)))->toBe($sorted($by['campaigns']))
        ->and($money->forSources($this->ws, 'flows', [$flow->id], $from, $to))->toBe($by['flows'])
        ->and($by['flows'][$flow->id])->toBe(['revenue' => '140000.00', 'orders' => 2]);
});

it('la lista y el reporte de automatizaciones traen respuestas y ventas en el chat', function () {
    $flow = $this->inWs(fn () => Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Recompra', 'status' => 'active', 'trigger' => ['type' => 'manual']]));
    $fer = $this->contact('Fer');
    moneyMessage($this, $fer, 'out', '2026-12-10 10:00:00', ['flow_id' => $flow->id, 'source_type' => 'flow']);
    moneyMessage($this, $fer, 'in', '2026-12-10 10:30:00');
    $team = moneyMessage($this, $fer, 'out', '2026-12-10 10:40:00', ['source_type' => 'inbox', 'kind' => 'service']);
    moneyOrder($this, $fer, 25000, '2026-12-10 12:00:00', ['attributed_message_id' => $team]);
    moneyOrder($this, $fer, 80000, '2026-12-11 12:00:00', ['attributed_flow_id' => $flow->id]);

    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/flows")->assertOk();
    $month = collect($res->json('data'))->firstWhere('name', 'Recompra')['month'];
    expect($month)->toMatchArray(['revenue' => '80000.00', 'orders' => 1, 'replied' => 1, 'chat_sales' => ['revenue' => '25000.00', 'orders' => 1]])
        ->and($res->json('meta.totals'))->toMatchArray(['revenue' => '80000.00', 'orders' => 1, 'replied' => 1, 'chat_sales' => ['revenue' => '25000.00', 'orders' => 1], 'messages' => 1])
        // Su primera venta es del 12 de noviembre: no hay un tramo con qué comparar (0.84.0).
        ->and($res->json('meta.totals'))->toMatchArray(['previous' => null]);

    $summary = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/flows/{$flow->publicId()}/analytics?days=30")->assertOk()->json('summary');
    expect($summary)->toMatchArray(['attributed_orders' => 1, 'attributed_revenue' => '80000.00', 'replied' => 1,
        'chat_sales' => ['revenue' => '25000.00', 'orders' => 1], 'window_days' => 5]);
});
