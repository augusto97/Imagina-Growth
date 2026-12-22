<?php

use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Commerce\Jobs\ChangeCurrency;
use App\Domain\Commerce\Support\CurrencyChange;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Cambiar la moneda del negocio (0.76.0): antes solo cambiaba la etiqueta y 400.000 pesos pasaban a verse como 400.000
 * dólares. Ahora se dice antes qué implica, se rehace todo desde lo que se pagó y lo que no se puede pasar lo impide.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Tienda Caracas', 'COP');
    $this->url = "/api/w/{$this->ws->publicId()}";
    ExchangeRates::store('2026-11-01', ['COP' => 4000.0, 'VES' => 500.0], 'prueba');
    ExchangeRates::store('2026-12-01', ['COP' => 5000.0], 'prueba');
    $this->id = fn () => strtoupper((string) Str::ulid());
    $this->insert = function (string $table, array $cols, ?Workspace $ws = null) {
        $id = ($this->id)();
        DB::table($table)->insert($cols + ['id' => $id, 'workspace_id' => ($ws ?? $this->ws)->id]);

        return $id;
    };
    $this->order = function (string $contact, string $day, array $cols, ?Workspace $ws = null) {
        return ($this->insert)('orders', $cols + ['site_id' => 'S1', 'external_id' => (string) random_int(1, 999_999_999), 'contact_id' => $contact, 'status' => 'completed',
            'is_paid' => true, 'paid_at' => $day.' 12:00:00', 'created_at' => $day.' 12:00:00', 'updated_at' => $day.' 12:00:00.123'], $ws);
    };
    $this->contact = fn (array $cols = [], ?Workspace $ws = null) => ($this->insert)('contacts', $cols + ['created_at' => now(), 'updated_at' => now()], $ws);
    $this->of = fn (string $table, string $id) => DB::table($table)->where('id', $id)->first();
    $this->reasons = fn (string $to = 'USD') => array_column($this->actingAs($this->owner)->getJson("{$this->url}/currency-change?to={$to}")->assertOk()->json('blocked'), 'count', 'reason');
});

it('dice qué implica antes de guardar, rehace los montos en segundo plano y repetirlo no cambia nada', function () {
    Queue::fake([ChangeCurrency::class]);
    $ana = ($this->contact)(['orders_count' => 2, 'revenue_total_ws' => 480000, 'aov_ws' => 240000, 'predicted_clv_12m_ws' => 900000]);
    $pesos = ($this->order)($ana, '2026-11-10', ['currency' => 'COP', 'total' => 400000, 'shipping' => 40000, 'total_ws' => 400000, 'net_ws' => 360000, 'cost_ws' => 80000]);
    $dolares = ($this->order)($ana, '2026-12-10', ['currency' => 'USD', 'total' => 20, 'total_ws' => 80000, 'net_ws' => 80000]);
    // Sin pagar y de antes de la primera tasa: no impide nada, queda sin convertir.
    $viejo = ($this->order)($ana, '2026-10-01', ['currency' => 'COP', 'total' => 1000, 'total_ws' => 1000, 'net_ws' => 1000, 'is_paid' => false, 'paid_at' => null, 'status' => 'pending']);
    DB::table('order_items')->insert(['id' => ($this->id)(), 'workspace_id' => $this->ws->id, 'order_id' => $pesos, 'external_product_id' => '88', 'name' => 'Pintura', 'category_ids' => '[]', 'qty' => 2, 'unit_price' => 180000, 'line_total' => 360000, 'cost' => 40000]);
    $cart = ($this->insert)('carts', ['site_id' => 'S1', 'token' => 'c1', 'status' => 'abandoned', 'currency' => 'COP', 'subtotal' => 100000, 'subtotal_ws' => 100000, 'last_activity_at' => '2026-12-05 12:00:00', 'created_at' => now(), 'updated_at' => now()]);
    $lead = ($this->insert)('leads', ['pipeline_id' => 'P1', 'contact_id' => $ana, 'stage' => 'won', 'won_at' => now(), 'won_order_id' => $pesos, 'value_ws' => 400000, 'created_at' => now(), 'updated_at' => now()]);
    $typed = ($this->insert)('leads', ['pipeline_id' => 'P1', 'contact_id' => $ana, 'stage' => 'new', 'value_ws' => 500000, 'created_at' => now(), 'updated_at' => now()]);
    $commission = ($this->insert)('affiliate_conversions', ['affiliate_id' => 'A1', 'order_id' => $pesos, 'via' => 'link', 'amount_ws' => 360000, 'commission_ws' => 36000, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
    $insight = app(CurrentWorkspace::class)->run($this->ws, fn () => Insight::query()->create(['detector_key' => 'x', 'fingerprint' => 'x', 'severity' => 'high', 'title' => 'Pierdes $1.200.000', 'facts' => [], 'estimated_impact_ws' => '1200000', 'status' => 'new']));
    DB::table('insights')->update(['created_at' => now()->subDay()]);
    $segment = app(CurrentWorkspace::class)->run($this->ws, fn () => Segment::query()->create(['name' => 'Gastan poco', 'kind' => Segment::KIND_DYNAMIC, 'last_computed_at' => now(),
        'definition' => ['op' => 'and', 'conditions' => [['type' => 'purchase', 'field' => 'total_spent', 'operator' => 'lt', 'value' => 100000]]]]));
    // Otro negocio: nada suyo cambia.
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra', 'COP');
    $otherOrder = ($this->order)(($this->contact)(ws: $other), '2026-11-10', ['currency' => 'COP', 'total' => 400000, 'total_ws' => 400000], $other);

    $this->actingAs($this->owner)->getJson("{$this->url}/currency-change?to=usd")->assertOk()
        ->assertExactJson(['from' => 'COP', 'to' => 'USD', 'orders' => 3, 'carts' => 1, 'typed_leads' => 1, 'blocked' => []]);
    $this->actingAs($this->owner)->patchJson($this->url, ['currency' => 'USD'])->assertOk()->assertJsonPath('currency', 'USD')->assertJsonPath('settings.currency_change.finished_at', null);
    Queue::assertPushedOn('analytics', ChangeCurrency::class);
    expect(CurrencyChange::running($this->ws->refresh()))->toBeTrue()
        // Mientras corre no se puede volver a cambiar.
        ->and(($this->reasons)('COP'))->toHaveKey('running');
    $this->actingAs($this->owner)->patchJson($this->url, ['currency' => 'COP'])->assertUnprocessable()->assertJsonValidationErrors('currency');

    Queue::fake();
    $check = function () use ($ana, $pesos, $dolares, $viejo, $cart, $lead, $typed, $commission, $insight, $segment, $otherOrder) {
        expect(($this->of)('orders', $pesos))->toMatchObject(['total_ws' => '100.00', 'net_ws' => '90.00', 'cost_ws' => '20.00', 'updated_at' => '2026-11-10 12:00:00.123'])
            ->and(($this->of)('orders', $dolares))->toMatchObject(['total_ws' => '20.00', 'net_ws' => '20.00', 'cost_ws' => null])
            ->and(($this->of)('orders', $viejo)->total_ws)->toBeNull()
            ->and(($this->of)('orders', $otherOrder)->total_ws)->toBe('400000.00')
            ->and(($this->of)('carts', $cart)->subtotal_ws)->toBe('20.00')
            ->and(($this->of)('contacts', $ana))->toMatchObject(['revenue_total_ws' => '120.00', 'aov_ws' => '60.00', 'predicted_clv_12m_ws' => null])
            ->and(($this->of)('leads', $lead)->value_ws)->toBe('100.00')
            // Lo escrito a mano no se toca: se avisa antes.
            ->and(($this->of)('leads', $typed)->value_ws)->toBe('500000.00')
            ->and(($this->of)('affiliate_conversions', $commission))->toMatchObject(['amount_ws' => '90.00', 'commission_ws' => '9.00'])
            ->and(($this->of)('insights', $insight->id))->toMatchObject(['status' => 'expired', 'estimated_impact_ws' => null])
            ->and(($this->of)('segments', $segment->id))->toMatchObject(['member_count' => 1, 'revenue_ws' => '120.00']);
    };
    app()->call([new ChangeCurrency($this->ws->id), 'handle'], ['current' => tap(app(CurrentWorkspace::class))->set($this->ws->refresh())]);
    $check();
    expect(CurrencyChange::running($this->ws->refresh()))->toBeFalse();
    // Ni eventos, ni conversiones, ni automatizaciones: nada quedó en cola.
    Queue::assertNothingPushed();

    // Si se cortó antes de anotar que terminó, repetirlo deja lo mismo.
    DB::update("UPDATE workspaces SET settings = JSON_SET(settings, '$.currency_change.finished_at', NULL) WHERE id = ?", [$this->ws->id]);
    app()->call([new ChangeCurrency($this->ws->id), 'handle'], ['current' => tap(app(CurrentWorkspace::class))->set($this->ws->refresh())]);
    $check();
});

it('el valor de los chats calificados pasa una sola vez', function () {
    $score = ($this->insert)('ai_conversation_scores', ['conversation_id' => 'C1', 'latest' => true, 'score' => 5, 'resolution' => 'ai', 'sentiment' => 'neutral', 'outcome' => 'sale', 'outcome_value_ws' => 50000, 'source' => 'ai', 'scored_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs($this->owner)->patchJson($this->url, ['currency' => 'USD'])->assertOk();
    expect(($this->of)('ai_conversation_scores', $score)->outcome_value_ws)->toBe('10.00');

    DB::update("UPDATE workspaces SET settings = JSON_SET(settings, '$.currency_change.finished_at', NULL) WHERE id = ?", [$this->ws->id]);
    $this->artisan('igr:fx:fill-missing')->assertSuccessful(); // la noche retoma el que quedó a medias
    expect(($this->of)('ai_conversation_scores', $score)->outcome_value_ws)->toBe('10.00')->and(CurrencyChange::running($this->ws->refresh()))->toBeFalse();
});

it('no deja cambiarla si hay ventas sin tasa ese día o dinero que no se puede pasar, y dice qué', function () {
    $ana = ($this->contact)(['wallet_balance_ws' => 20000]);
    ($this->order)($ana, '2026-10-20', ['currency' => 'COP', 'total' => 1000, 'total_ws' => 1000]);
    ($this->order)($ana, '2026-11-20', ['currency' => 'COP', 'total' => 1000, 'total_ws' => 1000]);
    // Ya no suma (sin tasa hacia pesos): cambiar de moneda no la empeora.
    ($this->order)($ana, '2026-10-20', ['currency' => 'PEN', 'total' => 1000, 'total_ws' => null]);
    ($this->insert)('leads', ['pipeline_id' => 'P1', 'contact_id' => $ana, 'stage' => 'won', 'won_at' => now(), 'value_ws' => 500000, 'created_at' => now(), 'updated_at' => now()]);
    ($this->insert)('payment_accounts', ['provider' => 'wompi', 'config' => 'x', 'currency' => 'COP', 'created_at' => now(), 'updated_at' => now()]);
    ($this->insert)('payment_links', ['payment_account_id' => 'A1', 'provider' => 'wompi', 'concept' => 'Abono', 'amount' => 5000, 'currency' => 'COP', 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
    ($this->insert)('loyalty_programs', ['status' => 'active', 'earn_rules' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $segment = Segment::query()->create(['name' => 'Gastan mucho', 'kind' => Segment::KIND_DYNAMIC, 'definition' => ['op' => 'and', 'conditions' => [['type' => 'purchase', 'field' => 'total_spent', 'operator' => 'gt', 'value' => 100000]]]]);
        $flow = fn (array $trigger, string $status = Flow::ACTIVE) => Flow::query()->forceCreate(['workspace_id' => $this->ws->id, 'name' => 'F', 'status' => $status, 'trigger' => $trigger]);
        $flow(['type' => 'segment', 'segment_id' => $segment->publicId(), 'on' => 'entered']);
        $flow(['type' => 'threshold', 'metric' => 'revenue_total_ws', 'operator' => 'gte', 'value' => 100000]);
        $flow(['type' => 'threshold', 'metric' => 'revenue_total_ws', 'operator' => 'gte', 'value' => 100000], 'paused');
        $flow(['type' => 'threshold', 'metric' => 'orders_count', 'operator' => 'gte', 'value' => 3]);
    });

    $blocked = $this->actingAs($this->owner)->getJson("{$this->url}/currency-change?to=USD")->assertOk()->json('blocked');
    expect($blocked[0])->toBe(['reason' => 'rates', 'count' => 1, 'since' => '2026-11-01', 'currency' => 'COP'])
        ->and(array_column($blocked, 'count', 'reason'))->toBe(['rates' => 1, 'payment_account' => 1, 'charges' => 1, 'won_leads' => 1, 'wallet' => 1, 'points' => 1, 'flows' => 2]);
    $this->actingAs($this->owner)->patchJson($this->url, ['currency' => 'USD'])->assertUnprocessable()->assertJsonValidationErrors('currency');
    expect($this->ws->refresh()->currency)->toBe('COP')->and(($this->of)('contacts', $ana)->wallet_balance_ws)->toBe('20000.00');

    // Con una tasa fijada a mano desde antes, esas ventas ya no lo impiden.
    DB::table('fx_rate_overrides')->insert(['currency' => 'COP', 'rate' => 4000, 'effective_from' => '2026-10-01', 'created_at' => now(), 'updated_at' => now()]);
    expect(($this->reasons)())->not->toHaveKey('rates')
        // Sin ninguna tasa hacia esa moneda, todas las ventas lo impiden.
        ->and(($this->reasons)('PEN')['rates'])->toBe(2);
});

it('guardar otros datos no toca los montos, y solo quien administra el negocio lo ve', function () {
    Queue::fake([ChangeCurrency::class]);
    $this->actingAs($this->owner)->patchJson($this->url, ['currency' => 'cop', 'name' => 'Otro nombre'])->assertOk();
    Queue::assertNotPushed(ChangeCurrency::class);
    expect($this->ws->refresh()->setting('currency_change'))->toBeNull();
    $this->actingAs($this->owner)->patchJson($this->url, ['currency' => '$$$'])->assertUnprocessable();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("{$this->url}/currency-change?to=USD")->assertForbidden();
});

it('las cifras en caché de la moneda de antes no se muestran con la nueva', function () {
    config(['igr.analytics.cache' => true]);
    MetricQueryRunner::remember($this->ws, 'x', fn () => 'pesos');
    MetricQueryRunner::rememberHourly($this->ws, 'x', fn () => 'pesos');
    $this->actingAs($this->owner)->patchJson($this->url, ['currency' => 'USD'])->assertOk();
    $this->ws->refresh();
    expect(MetricQueryRunner::remember($this->ws, 'x', fn () => 'dólares'))->toBe('dólares')->and(MetricQueryRunner::rememberHourly($this->ws, 'x', fn () => 'dólares'))->toBe('dólares');
});
