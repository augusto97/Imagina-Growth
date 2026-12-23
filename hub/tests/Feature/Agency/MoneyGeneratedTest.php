<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Support\Cache\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

function agencyUlid(): string
{
    return strtoupper((string) Str::ulid());
}

/** Un pedido por módulo (y los que no cuentan) en noviembre de 2026; uno de flujo en octubre. */
function agencySeedMoney(AgencyWorld $w): void
{
    $ws = $w->a;
    $msg = function (string $source) use ($ws): string {
        $id = agencyUlid();
        DB::table('messages')->insert(['id' => $id, 'workspace_id' => $ws->id, 'channel' => 'whatsapp', 'kind' => 'marketing', 'source_type' => $source, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    };
    $cart = function (array $cols) use ($ws): string {
        $id = agencyUlid();
        DB::table('carts')->insert($cols + ['id' => $id, 'workspace_id' => $ws->id, 'site_id' => 'S1', 'token' => Str::random(20), 'last_activity_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    };

    AgencyWorld::order($ws, 100000, ['attributed_affiliate_id' => agencyUlid(), 'attributed_flow_id' => agencyUlid()]);
    AgencyWorld::order($ws, 200000, ['attributed_flow_id' => agencyUlid()]);
    AgencyWorld::order($ws, 50000, ['attributed_campaign_id' => agencyUlid()]);
    $agentOrder = AgencyWorld::order($ws, 70000);
    $agentCart = $cart(['order_id' => $agentOrder]);
    DB::table('ai_agent_turns')->insert(['id' => agencyUlid(), 'workspace_id' => $ws->id, 'conversation_id' => agencyUlid(), 'mode' => 'auto', 'status' => 'replied', 'cart_id' => $agentCart, 'created_at' => now(), 'updated_at' => now()]);
    AgencyWorld::order($ws, 30000, ['attributed_message_id' => $msg('inbox')]);
    AgencyWorld::order($ws, 40000, ['attributed_widget_id' => agencyUlid()]);
    $cart(['recovered_order_id' => AgencyWorld::order($ws, 60000)]);
    AgencyWorld::order($ws, 20000, ['attributed_message_id' => $msg('api')]);
    AgencyWorld::order($ws, 500000);                                                       // la tienda sola
    AgencyWorld::order($ws, 999, ['is_paid' => false, 'paid_at' => null, 'attributed_flow_id' => agencyUlid()]);
    AgencyWorld::order($ws, 888, ['status' => 'cancelled', 'attributed_flow_id' => agencyUlid()]);
    AgencyWorld::order($ws, 100000, ['attributed_flow_id' => agencyUlid(), 'paid_at' => now()->subMonth()->subHour()]); // octubre
    AgencyWorld::order($w->b, 777777, ['attributed_flow_id' => agencyUlid()]);             // otro cliente
}

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-18 15:00:00', 'America/Bogota'));
    $this->w = AgencyWorld::make($this);
    agencySeedMoney($this->w);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('cuenta cada pedido una sola vez, en el primer módulo que lo explica', function () {
    [$from, $to] = MoneyGenerated::month($this->w->a);
    $m = app(MoneyGenerated::class)->forWorkspace($this->w->a, $from, $to);
    $by = collect($m['modules'])->keyBy('key');

    expect($from->toDateString())->toBe('2026-11-01')
        ->and((float) $m['total'])->toBe(570000.0)
        ->and($m['orders'])->toBe(8)
        ->and((float) $m['store_total'])->toBe(1070000.0)
        ->and($m['store_orders'])->toBe(9)
        ->and($m['share_pct'])->toBe(53.3)
        ->and((float) $by['affiliates']['revenue'])->toBe(100000.0)
        ->and((float) $by['flows']['revenue'])->toBe(200000.0)
        ->and($by['flows']['orders'])->toBe(1)
        ->and((float) $by['campaigns']['revenue'])->toBe(50000.0)
        ->and((float) $by['ai_agent']['revenue'])->toBe(70000.0)
        ->and((float) $by['inbox']['revenue'])->toBe(30000.0)
        ->and((float) $by['widgets']['revenue'])->toBe(40000.0)
        ->and((float) $by['recovered_carts']['revenue'])->toBe(60000.0)
        ->and((float) $by['messages']['revenue'])->toBe(20000.0)
        ->and($m['modules'][0]['key'])->toBe('flows');

    // La suma por módulo es el total: nada se cuenta dos veces.
    expect(array_sum(array_map(fn ($x) => (float) $x['revenue'], $m['modules'])))->toBe(570000.0);

    [$prevFrom, $prevTo] = MoneyGenerated::month($this->w->a, $from->subDay());
    expect((float) app(MoneyGenerated::class)->forWorkspace($this->w->a, $prevFrom, $prevTo)['total'])->toBe(100000.0);
});

it('parte el mismo dinero generado en chats, automatizaciones, campañas y lo demás (0.29.0, R2)', function () {
    [$from, $to] = MoneyGenerated::month($this->w->a);
    $money = app(MoneyGenerated::class);
    $p = $money->parts($this->w->a, $from, $to);
    $revenue = array_map(fn (array $x) => (float) $x['revenue'], $p['parts']);

    expect(array_keys($p['parts']))->toBe(MoneyGenerated::PARTS)
        ->and((float) $p['total'])->toBe(570000.0)
        ->and($p['orders'])->toBe(8)
        ->and($revenue)->toBe(['ai' => 70000.0, 'team' => 30000.0, 'leads' => 0.0, 'flows' => 200000.0, 'campaigns' => 50000.0, 'other' => 220000.0])
        ->and(array_sum($revenue))->toBe((float) $money->forWorkspace($this->w->a, $from, $to)['total'])
        ->and($revenue['ai'] + $revenue['team'] + $revenue['leads'])->toBe((float) $money->fromConversations($this->w->a, $from, $to)['total']);

    // La lista de cada parte (la hoja de detalle del Inicio) suma su parte.
    foreach (['flows', 'campaigns', 'other'] as $scope) {
        $list = $money->listSales($this->w->a, $from, $to, $scope, 100);
        expect(array_sum(array_map(fn ($r) => (float) $r['amount'], $list['rows'])))->toBe($revenue[$scope]);
    }
    // Lo demás por módulo (0.59.0): de mayor a menor y suma lo demás.
    $modules = collect($p['other_modules']);
    expect((float) $modules->sum(fn ($m) => (float) $m['revenue']))->toBe($revenue['other'])
        ->and($modules->sum('orders'))->toBe($p['parts']['other']['orders'])
        ->and($modules->pluck('revenue')->map(fn ($v) => (float) $v)->all())->toBe($modules->pluck('revenue')->map(fn ($v) => (float) $v)->sortDesc()->values()->all())
        ->and($modules->pluck('key')->intersect(['flows', 'campaigns', 'ai_agent', 'inbox'])->all())->toBe([]);
    expect(MoneyGenerated::partOf(null, null))->toBeNull()
        ->and(MoneyGenerated::partOf('flows', 'ai'))->toBe('ai')
        ->and(MoneyGenerated::partOf('quotes', null))->toBe('other');
});

/** Un chat por este canal; con `$cart`, el que armó ese carrito con la IA. */
function agencyChat(string $workspaceId, string $channel, ?string $cart = null): string
{
    $account = agencyUlid();
    DB::table('channel_accounts')->insert(['id' => $account, 'workspace_id' => $workspaceId, 'channel' => $channel, 'provider' => 'meta_cloud', 'display_name' => 'Canal',
        'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $chat = agencyUlid();
    DB::table('conversations')->insert(['id' => $chat, 'workspace_id' => $workspaceId, 'contact_id' => agencyUlid(), 'channel_account_id' => $account, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
    if ($cart !== null) {
        DB::table('ai_agent_turns')->where('workspace_id', $workspaceId)->where('cart_id', $cart)->update(['conversation_id' => $chat]);
    }

    return $chat;
}

it('reparte el mismo dinero generado por el canal por el que llegó cada venta: lo de un chat va en su canal (0.84.0, M3)', function () {
    [$from, $to] = MoneyGenerated::month($this->w->a);
    $money = app(MoneyGenerated::class);
    $cart = (string) DB::table('ai_agent_turns')->where('workspace_id', $this->w->a->id)->value('cart_id');
    agencyChat($this->w->a->id, 'whatsapp', $cart);
    // Un enlace que mandó el equipo por el chat de la web.
    $message = agencyUlid();
    DB::table('messages')->insert(['id' => $message, 'workspace_id' => $this->w->a->id, 'channel' => 'web', 'kind' => 'service', 'source_type' => 'inbox', 'created_at' => now(), 'updated_at' => now()]);
    AgencyWorld::order($this->w->a, 25000, ['attributed_message_id' => $message]);
    $by = collect($money->byChannel($this->w->a, $from, $to))->keyBy('channel');

    // Afiliados → referidos; flujo y campaña sin mensaje → sin canal; lo que cerró la IA y lo de la bandeja → el canal de su
    // chat, igual que los otros mensajes; widget y carrito restaurado → tu web, con el chat de la web.
    expect((float) $by['referrals']['revenue'])->toBe(100000.0)
        ->and((float) $by['other']['revenue'])->toBe(250000.0)
        ->and($by->has('chats'))->toBeFalse()
        ->and((float) $by['whatsapp']['revenue'])->toBe(120000.0)
        ->and($by['whatsapp']['orders'])->toBe(3)
        ->and((float) $by['web']['revenue'])->toBe(125000.0)
        ->and(array_sum(array_map(fn ($x) => (float) $x['revenue'], $by->all())))->toBe((float) $money->forWorkspace($this->w->a, $from, $to)['total'])
        ->and($by->keys()->first())->toBe('other');

    // Cada canal dice cuánto de lo suyo fue por un chat: la suma es la de «por tus chats».
    expect((float) $by['whatsapp']['chats'])->toBe(100000.0)
        ->and((float) $by['web']['chats'])->toBe(25000.0)
        ->and((float) $by['referrals']['chats'])->toBe(0.0)
        ->and($by->sum(fn ($x) => (float) $x['chats']))->toBe((float) $money->fromConversations($this->w->a, $from, $to)['total']);

    // Sin el chat (se borró), la venta de la IA no desaparece: queda sin canal registrado.
    DB::table('ai_agent_turns')->where('cart_id', $cart)->update(['conversation_id' => agencyUlid()]);
    $gone = collect($money->byChannel($this->w->a, $from, $to))->keyBy('channel');
    expect((float) $gone['other']['revenue'])->toBe(320000.0)->and((float) $gone['other']['chats'])->toBe(70000.0);
});

it('en un negocio de servicios los leads ganados son las ventas y suman al módulo que los captó', function () {
    $ws = $this->w->b;
    [$from, $to] = MoneyGenerated::month($ws);
    $base = app(MoneyGenerated::class)->forWorkspace($ws, $from, $to); // los pedidos que ya trae el fixture
    $lead = function (string $origin, ?string $value, string $stage = 'won', ?string $wonAt = '2026-11-10 15:00:00') use ($ws): void {
        DB::table('leads')->insert(['id' => agencyUlid(), 'workspace_id' => $ws->id, 'contact_id' => agencyUlid(), 'stage' => $stage, 'origin' => $origin,
            'value_ws' => $value, 'won_at' => $stage === 'won' ? $wonAt : null, 'created_at' => now(), 'updated_at' => now()]);
    };
    $lead('form', '500000');
    $lead('whatsapp', '250000');
    $lead('booking', '300000');
    $lead('quote', '200000');
    $lead('manual', '1000000');                       // venta del negocio, no la captó la plataforma
    $lead('form', '900000', 'lost');                  // perdido: no cuenta
    $lead('form', '700000', 'proposal');              // abierto: no cuenta
    $lead('quote', '400000', 'won', '2026-10-20 15:00:00'); // otro mes

    $m = app(MoneyGenerated::class)->forWorkspace($ws, $from, $to);
    $by = collect($m['modules'])->keyBy('key');
    expect((float) $m['total'] - (float) $base['total'])->toBe(1250000.0)
        ->and($m['orders'] - $base['orders'])->toBe(4)
        ->and((float) $m['store_total'] - (float) $base['store_total'])->toBe(2250000.0)
        ->and($m['store_orders'] - $base['store_orders'])->toBe(5)
        ->and((float) $by['leads']['revenue'])->toBe(750000.0)
        ->and($by['leads']['orders'])->toBe(2)
        ->and((float) $by['bookings']['revenue'])->toBe(300000.0)
        ->and((float) $by['quotes']['revenue'])->toBe(200000.0);
});

it('el panel muestra dinero, cambio, salud, hallazgos críticos y facturación por cliente', function () {
    $w = $this->w;
    DB::table('insights')->insert([
        ['id' => agencyUlid(), 'workspace_id' => $w->a->id, 'detector_key' => 'x', 'severity' => 'critical', 'title' => 'Caída de ventas', 'facts' => '{}', 'status' => 'new', 'created_at' => now(), 'updated_at' => now()],
        ['id' => agencyUlid(), 'workspace_id' => $w->a->id, 'detector_key' => 'y', 'severity' => 'critical', 'title' => 'Descartado', 'facts' => '{}', 'status' => 'dismissed', 'created_at' => now(), 'updated_at' => now()],
        ['id' => agencyUlid(), 'workspace_id' => $w->c->id, 'detector_key' => 'z', 'severity' => 'critical', 'title' => 'Ajeno', 'facts' => '{}', 'status' => 'new', 'created_at' => now(), 'updated_at' => now()],
    ]);

    // Vende desde septiembre: octubre es un mes entero con qué comparar (0.84.0).
    AgencyWorld::order($w->a, 50000, ['paid_at' => CarbonImmutable::parse('2026-09-05 12:00', 'America/Bogota')->utc()]);
    // Después del 18 de octubre a la misma hora: no entra en la comparación (0.76.0: los mismos días del mes pasado).
    AgencyWorld::order($w->a, 900000, ['attributed_flow_id' => agencyUlid(), 'paid_at' => CarbonImmutable::parse('2026-10-25 12:00', 'America/Bogota')->utc()]);

    $res = $this->actingAs($w->owner)->getJson($w->api($w->a, 'agency/overview'))->assertOk();
    $a = collect($res->json('clients'))->firstWhere('id', $w->a->publicId());
    expect((float) $a['money']['total'])->toBe(570000.0)
        ->and((float) $a['money']['previous_total'])->toBe(100000.0)
        ->and($a['money']['delta_pct'])->toEqual(470.0)
        ->and($a['money']['top_module'])->toBe('flows')
        ->and($a['critical_insights'])->toBe(1)
        ->and($a['health']['status'])->toBe('no_sites')
        ->and($res->json('totals.critical_insights'))->toBe(1)
        ->and((float) $res->json('totals.money_by_currency.COP'))->toBe(570000.0 + 777777.0);
});

it('R18: un cliente nuevo no sale con «+470 %» contra un mes en el que casi no existía', function () {
    $clients = $this->actingAs($this->w->owner)->getJson($this->w->api($this->w->a, 'agency/overview'))->assertOk()->json('clients');
    $a = collect($clients)->firstWhere('id', $this->w->a->publicId());

    expect((float) $a['money']['previous_total'])->toBe(100000.0)->and($a['money']['delta_pct'])->toBeNull();
});

/*
 * 0.15.0: ventas desde conversaciones (la métrica que guía, inteligencia.md §1): lo que cerró la IA, lo que cerró el
 * equipo desde la bandeja y los clientes ganados que llegaron por un chat; cada venta una vez y con la misma regla.
 */
it('las ventas desde conversaciones: la IA, el equipo y los leads ganados por chat, sin contar dos veces', function () {
    $lead = fn (string $origin, int $value) => DB::table('leads')->insert(['id' => agencyUlid(), 'workspace_id' => $this->w->a->id, 'contact_id' => agencyUlid(),
        'origin' => $origin, 'stage' => 'won', 'won_at' => now(), 'value_ws' => $value, 'created_at' => now(), 'updated_at' => now()]);
    $lead('whatsapp', 90000);
    $lead('form', 15000);                                                                  // ganado por la web: no es de un chat
    [$from, $to] = MoneyGenerated::month($this->w->a);
    $money = app(MoneyGenerated::class);
    $c = $money->fromConversations($this->w->a, $from, $to);

    expect($c['total'])->toBe('190000.00')
        ->and($c['orders'])->toBe(3)
        ->and($c['ai'])->toBe(['revenue' => '70000.00', 'orders' => 1])
        ->and($c['team'])->toBe(['revenue' => '30000.00', 'orders' => 1])
        ->and($c['leads'])->toBe(['revenue' => '90000.00', 'orders' => 1])
        ->and((float) $c['store_total'])->toBe(1175000.0)
        ->and($c['share_pct'])->toBe(16.2)
        ->and($c['window_days'])->toBe(5);

    // El pedido con afiliado y flujo, el de campaña y el del otro cliente no cuentan aquí.
    $list = $money->listSales($this->w->a, $from, $to, 'conversations');
    expect($list['total'])->toBe(3)
        ->and(collect($list['rows'])->pluck('by')->sort()->values()->all())->toBe(['ai', 'leads', 'team'])
        ->and($money->listSales($this->w->a, $from, $to, 'ai')['total'])->toBe(1)
        ->and($money->listSales($this->w->a, $from, $to, 'generated')['total'])->toBe(10);

    // La ventana de atribución propia del espacio de trabajo se dice tal cual («Cómo lo contamos»).
    $this->w->a->forceFill(['settings' => ['attribution' => ['click_days' => 3]]])->save();
    expect($money->fromConversations($this->w->a->fresh(), $from, $to)['window_days'])->toBe(3);
});

/*
 * 0.23.0 (varios agentes, docs/diseno/varios-agentes.md §3.6): lo que cerró la IA se reparte por agente con el agente del
 * último turno que armó el carrito; los turnos de antes (sin agente) son del principal y la suma no cambia.
 */
it('reparte las ventas de la IA por agente con el último turno que armó el carrito', function () {
    $ws = $this->w->a;
    $agent = agencyUlid();
    DB::table('ai_agents')->insert(['id' => $agent, 'workspace_id' => $ws->id, 'key' => 'ventas', 'name' => 'Ventas', 'role' => 'sales', 'status' => 'active',
        'position' => 1, 'pending_delete' => false, 'created_at' => now(), 'updated_at' => now()]);
    $order = AgencyWorld::order($ws, 45000);
    $cart = agencyUlid();
    DB::table('carts')->insert(['id' => $cart, 'workspace_id' => $ws->id, 'site_id' => 'S1', 'token' => Str::random(20), 'order_id' => $order,
        'last_activity_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    // El principal armó el carrito primero y Ventas lo cambió después: cuenta el último.
    $conversation = agencyUlid();
    $ids = collect([agencyUlid(), agencyUlid()])->sort()->values()->all();
    foreach ([null, $agent] as $i => $by) {
        DB::table('ai_agent_turns')->insert(['id' => $ids[$i], 'workspace_id' => $ws->id, 'conversation_id' => $conversation, 'mode' => 'auto', 'status' => 'replied',
            'cart_id' => $cart, 'ai_agent_id' => $by, 'created_at' => now()->addSeconds($i), 'updated_at' => now()]);
    }
    [$from, $to] = MoneyGenerated::month($ws);
    $c = app(MoneyGenerated::class)->fromConversations($ws, $from, $to);

    expect($c['ai'])->toBe(['revenue' => '115000.00', 'orders' => 2])
        ->and($c['agents'])->toBe(['main' => ['revenue' => '70000.00', 'orders' => 1], 'ventas' => ['revenue' => '45000.00', 'orders' => 1]]);
});

it('en una petición de lectura arma las ventas del periodo una vez y otro periodo las vuelve a calcular (rendimiento)', function () {
    $orders = 0;
    DB::listen(function ($q) use (&$orders) {
        if (str_contains($q->sql, 'from `orders` as `o`')) {
            $orders++;
        }
    });
    [$from, $to] = MoneyGenerated::month($this->w->a);
    $money = app(MoneyGenerated::class);

    $live = $money->forWorkspace($this->w->a, $from, $to);
    expect($orders)->toBe(1);

    $memo = RequestMemo::current();
    $memo->enable();
    try {
        $orders = 0;
        $first = $money->forWorkspace($this->w->a, $from, $to);
        $second = $money->forWorkspace($this->w->a, $from, $to);
        $money->byChannel($this->w->a, $from, $to);
        expect($orders)->toBe(1)
            ->and($first)->toBe($live)
            ->and($second)->toBe($live);

        $money->forWorkspace($this->w->a, $from, $to->subDay());
        expect($orders)->toBe(2);
    } finally {
        $memo->disable();
    }

    $orders = 0;
    expect($money->forWorkspace($this->w->a, $from, $to))->toBe($live)->and($orders)->toBe(1);
});
