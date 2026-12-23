<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Commerce\Models\Order;
use App\Domain\Payments\Actions\ReversePaymentLink;
use App\Domain\Payments\Actions\SettlePaymentLink;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Jobs\SendLeadConversion;
use App\Domain\Services\Leads\Jobs\SendQualifiedLead;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Mover un lead que ya se ganó (0.84.0, modulos.md M18): sacarlo de «Compró» y devolverlo es la misma venta, lo que pagó por
 * enlaces nunca deja de contar, y «Deshacer» lo deja como estaba sin avisarle a nadie otra vez.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'America/Bogota'));
    [$this->site] = $this->connectedSite($this->ws);
    $this->ws->forceFill(['vertical' => 'store', 'currency' => 'COP'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
    Queue::fake([SendLeadConversion::class]);
    $this->lead = ($this->in)(fn () => Lead::query()->create([
        'workspace_id' => $this->ws->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'contact_id' => $this->contact->id, 'stage' => 'new',
        'origin' => 'whatsapp', 'score' => 40, 'temperature' => 'warm', 'score_reasons' => [], 'source' => ['channel' => 'whatsapp'], 'last_activity_at' => now(),
    ]));
    $this->travel(1)->hours();

    /** Las ventas desde hace 60 días: todas, lo que cuenta como lead y lo que cuenta como cobro. */
    $this->money = function (): array {
        $m = app(MoneyGenerated::class)->forWorkspace($this->ws, now()->subDays(60)->toImmutable(), now()->addDay()->toImmutable());

        return [(float) $m['store_total'], $m['store_orders']];
    };
    $this->order = function (string $number, string $total = '180000.00'): Order {
        $order = ($this->in)(fn () => Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => $number, 'number' => $number,
            'contact_id' => $this->contact->id, 'status' => 'processing', 'is_paid' => true, 'paid_at' => now(), 'currency' => 'COP', 'subtotal' => $total, 'total' => $total,
            'total_ws' => $total, 'refunded' => '0.00']));
        ($this->announce)($number);

        return $order;
    };
    $this->announce = function (string $number, string $event = 'order.paid'): void {
        $id = (string) Str::uuid7();
        event(new EventIngested($this->ws->id, $this->site->id, $event, $id, $this->contact->id, ['event_id' => $id, 'event' => $event, 'occurred_at' => now()->toIso8601String(),
            'source' => ['type' => 'server', 'platform' => 'wordpress', 'site_id' => $this->site->publicId()], 'properties' => ['order' => ['order_id' => $number]]]));
    };
    $this->pay = function (string $amount, string $kind = 'payment'): PaymentLink {
        $link = ($this->in)(fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'lead_id' => $this->lead->id, 'provider' => 'wompi',
            'kind' => $kind, 'concept' => 'Diseño del logo', 'amount' => $amount, 'currency' => 'COP', 'status' => 'pending', 'expires_at' => now()->addDays(2),
            'url' => 'https://checkout.wompi.co/l/x', 'external_id' => 'x'.Str::random(5), 'created_via' => 'lead']));
        ($this->in)(fn () => app(SettlePaymentLink::class)->handle($link, new GatewayPayment(id: 'tx-'.Str::random(5), status: 'approved', amount: $amount, currency: 'COP', paidAt: now()->toImmutable(), method: 'NEQUI')));

        return $link->refresh();
    };
    $this->move = fn (string $stage, array $more = []) => $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$this->lead->publicId()}/stage", ['stage' => $stage] + $more);
    $this->undo = fn (?object $user = null) => $this->actingAs($user ?? $this->owner)->postJson("{$this->api}/leads/{$this->lead->publicId()}/stage/undo");
    /** Cuántas veces salió un evento del lead a las automatizaciones. */
    $this->sent = [];
    Event::listen(EventIngested::class, function (EventIngested $e): void {
        $this->sent[$e->event] = ($this->sent[$e->event] ?? 0) + 1;
    });
});

it('sacar de «Compró» un lead que ganó un pedido y devolverlo no cuenta la venta dos veces ni la repite en los anuncios', function () {
    $order = ($this->order)('2001');
    $wonAt = $this->lead->refresh()->won_at;
    expect($this->lead->won_order_id)->toBe($order->id)->and(($this->money)())->toBe([180000.0, 1]);

    $this->travel(2)->days();
    ($this->move)('offer', ['leave_won' => true])->assertOk()->assertJsonPath('previous_order.number', '2001')->assertJsonPath('previous_order.amount', '180000.00');
    expect($this->lead->refresh()->won_order_id)->toBeNull()->and(($this->money)())->toBe([180000.0, 1]);

    ($this->move)('won', ['value' => 180000])->assertOk()->assertJsonPath('won_order', true)->assertJsonPath('previous_order', null);
    $this->lead->refresh();
    expect(($this->money)())->toBe([180000.0, 1])
        ->and($this->lead->won_order_id)->toBe($order->id)->and($this->lead->won_at->equalTo($wonAt))->toBeTrue()->and($this->lead->value_ws)->toBe('180000.00');
    Queue::assertNotPushed(SendLeadConversion::class);
    expect($this->sent['lead.won'])->toBe(1);

    // El mismo pedido otra vez (ya se entregó) no lo gana solo si el equipo lo sacó.
    ($this->move)('offer', ['leave_won' => true])->assertOk();
    ($this->announce)('2001', 'order.completed');
    expect($this->lead->refresh()->stage)->toBe('offer')->and(($this->money)())->toBe([180000.0, 1]);
});

it('si vuelve a «Compró» por otra venta, cuentan las dos', function () {
    ($this->order)('2001');
    ($this->move)('offer', ['leave_won' => true])->assertOk();
    ($this->move)('won', ['value' => 90000, 'same_order' => false])->assertOk()->assertJsonPath('won_order', false);
    expect(($this->money)())->toBe([270000.0, 2]);
    Queue::assertPushed(SendLeadConversion::class, 1);
    expect($this->sent['lead.won'])->toBe(2);
});

it('un CRM que lo devuelve sin decir nada más vuelve a la misma venta; si ese pedido se canceló, es una venta del equipo', function () {
    $order = ($this->order)('2001');
    $change = fn (string $to, ?string $value = null) => ($this->in)(fn () => app(ChangeLeadStage::class)->handle($this->ws, $this->lead->refresh(), $to, 'api', 'api', $value));
    $change('offer');
    $change('won');
    expect($this->lead->refresh()->won_order_id)->toBe($order->id)->and(($this->money)())->toBe([180000.0, 1]);

    $change('offer');
    $order->forceFill(['status' => 'cancelled'])->save();
    $this->actingAs($this->owner)->getJson("{$this->api}/leads/{$this->lead->publicId()}")->assertOk()->assertJsonPath('previous_order', null);
    $change('won', '120000');
    expect($this->lead->refresh()->won_order_id)->toBeNull()->and($this->lead->value_ws)->toBe('120000.00')->and(($this->money)())->toBe([120000.0, 1]);

    // Un negocio de más del doble no es el pedido chico con el que se había ganado.
    $change('offer');
    $order->forceFill(['status' => 'processing'])->save();
    ($this->in)(fn () => $this->lead->refresh()->forceFill(['last_win' => ['at' => now()->subDay()->toIso8601String(), 'left' => now()->toIso8601String(), 'value' => '180000.00', 'order' => $order->id]])->save());
    $change('won', '900000');
    expect($this->lead->refresh()->won_order_id)->toBeNull()->and(($this->money)())->toBe([1080000.0, 2]);
});

it('pasar de una etapa ganada a otra es la misma venta', function () {
    ($this->in)(function (): void {
        $p = Pipelines::for($this->lead);
        $p->forceFill(['stages' => [...$p->stages, ['key' => 'loyal', 'label' => 'Cliente fiel', 'kind' => 'won']]])->save();
    });
    $order = ($this->order)('2001');
    $wonAt = $this->lead->refresh()->won_at;
    $this->travel(3)->days();
    ($this->move)('loyal', ['value' => 180000])->assertOk();
    expect($this->lead->refresh()->won_order_id)->toBe($order->id)->and($this->lead->won_at->equalTo($wonAt))->toBeTrue()->and(($this->money)())->toBe([180000.0, 1])
        ->and($this->sent['lead.won'])->toBe(1);
    Queue::assertNotPushed(SendLeadConversion::class);
});

it('uno que ganó el equipo y se corrige en la semana conserva su fecha; más adelante es otra venta', function () {
    ($this->move)('won', ['value' => 500000])->assertOk();
    $first = $this->lead->refresh()->won_at;
    $this->travel(20)->days();
    ($this->move)('offer', ['leave_won' => true])->assertOk();
    expect(($this->money)())->toBe([0.0, 0]);
    $this->travel(3)->days();
    ($this->move)('won', ['value' => 450000])->assertOk();
    expect($this->lead->refresh()->won_at->equalTo($first))->toBeTrue()->and(($this->money)())->toBe([450000.0, 1])->and($this->sent['lead.won'])->toBe(1);

    ($this->move)('lost', ['leave_won' => true, 'lost_reason' => 'Se arrepintió'])->assertOk();
    $this->travel(9)->days();
    ($this->move)('won', ['value' => 400000])->assertOk();
    expect($this->lead->refresh()->won_at->isSameDay(now()))->toBeTrue()->and(($this->money)())->toBe([400000.0, 1])->and($this->sent['lead.won'])->toBe(2);
});

it('lo que pagó por un enlace sigue contando si su lead sale de «Compró», y no se suma otra vez al volver', function () {
    $link = ($this->pay)('150000.00');
    expect($link->counts_in)->toBe('lead')->and($this->lead->refresh()->stage)->toBe('won')->and(($this->money)())->toBe([150000.0, 1]);

    ($this->move)('contacted', ['leave_won' => true])->assertOk();
    expect(($this->money)())->toBe([150000.0, 1]);
    ($this->move)('lost', ['lost_reason' => 'Precio'])->assertOk();
    expect(($this->money)())->toBe([150000.0, 1]);

    // Vuelve con un valor menor que lo que ya pagó: vale lo pagado.
    ($this->move)('won', ['value' => 100000])->assertOk();
    expect($this->lead->refresh()->value_ws)->toBe('150000.00')->and(($this->money)())->toBe([150000.0, 1]);

    // Fuera de «Compró» paga otra vez, un mes después: cada pago cuenta una vez y en su fecha.
    ($this->move)('contacted', ['leave_won' => true])->assertOk();
    $this->travel(31)->days();
    ($this->pay)('50000.00');
    $month = app(MoneyGenerated::class)->forWorkspace($this->ws, now()->subDays(20)->toImmutable(), now()->addDay()->toImmutable());
    expect($this->lead->refresh()->stage)->toBe('won')->and($this->lead->value_ws)->toBe('50000.00')->and(($this->money)())->toBe([200000.0, 2])
        ->and((float) $month['store_total'])->toBe(50000.0);

    // Le devuelven todo: ya no hay venta.
    ($this->in)(function (): void {
        foreach (PaymentLink::query()->get() as $paid) {
            app(ReversePaymentLink::class)->byTeam($paid, $this->owner->id);
        }
    });
    expect($this->lead->refresh()->won_at)->toBeNull()->and(($this->money)())->toBe([0.0, 0]);
});

it('el pedido que gana un lead no borra lo que ya había pagado por un enlace', function () {
    ($this->pay)('50000.00', 'deposit');
    ($this->move)('contacted', ['leave_won' => true])->assertOk();
    ($this->order)('3001', '200000.00');
    expect($this->lead->refresh()->won_order_id)->not->toBeNull()->and(($this->money)())->toBe([250000.0, 2]);
});

it('mover un lead justo cuando entra su pago no lo deja a medias', function () {
    // La petición ya había leído el lead abierto cuando el pago lo gana.
    $stale = ($this->in)(fn () => Lead::query()->findOrFail($this->lead->id));
    ($this->pay)('150000.00');
    ($this->in)(fn () => app(ChangeLeadStage::class)->handle($this->ws, $stale, 'offer', 'user', $this->owner->id));
    $lead = $this->lead->refresh();
    expect($lead->stage)->toBe('offer')->and($lead->won_at)->toBeNull()->and(($this->money)())->toBe([150000.0, 1]);
    $this->actingAs($this->owner)->getJson("{$this->api}/leads?status=open")->assertOk()->assertJsonPath('meta.total', 1);
});

it('desde el panel, sacar uno ganado pide confirmarlo: si acaba de pagar no se mueve sin querer', function () {
    ($this->pay)('150000.00');
    ($this->move)('offer')->assertUnprocessable()->assertJsonValidationErrors(['leave_won' => 'ya está en «Compró»']);
    expect($this->lead->refresh()->stage)->toBe('won')->and(($this->money)())->toBe([150000.0, 1]);
    ($this->move)('offer', ['leave_won' => true])->assertOk();
    expect($this->lead->refresh()->stage)->toBe('offer');
});

it('«Deshacer» deja el lead como estaba, sin repetir automatizaciones ni avisos a los anuncios', function () {
    ($this->order)('2001');
    $before = $this->lead->refresh()->only(['stage', 'value_ws', 'won_order_id', 'lost_at', 'lost_reason']);
    $wonAt = $this->lead->won_at;
    ($this->move)('offer', ['leave_won' => true])->assertOk();
    $this->sent = [];
    ($this->undo)()->assertOk()->assertJsonPath('stage', 'won')->assertJsonPath('won_order', true);
    expect($this->lead->refresh()->only(array_keys($before)))->toBe($before)->and($this->lead->won_at->equalTo($wonAt))->toBeTrue()
        ->and($this->sent)->toBe([])->and(($this->money)())->toBe([180000.0, 1]);

    // En los reportes del embudo es como si no hubiera pasado, y la historia lo dice.
    $kinds = ($this->in)(fn () => LeadActivity::query()->where('lead_id', $this->lead->id)->orderBy('id')->pluck('kind')->all());
    expect($kinds)->toBe(['stage', 'stage_undone']);
    ($this->undo)()->assertUnprocessable(); // ya no hay nada que deshacer

    // El siguiente cambio de verdad sí les avisa.
    ($this->move)('offer', ['leave_won' => true])->assertOk();
    expect($this->sent['lead.stage_changed'])->toBe(1);
});

it('«Deshacer» un «Compró» por error: esa venta no existió, y la de verdad lleva su fecha', function () {
    ($this->move)('won', ['value' => 500000])->assertOk();
    Queue::assertPushed(SendLeadConversion::class, fn (SendLeadConversion $job) => $job->delay !== null);
    ($this->undo)()->assertOk()->assertJsonPath('stage', 'new')->assertJsonPath('value', null);
    expect(($this->money)())->toBe([0.0, 0])->and($this->lead->refresh()->first_response_at)->toBeNull();
    $this->travel(4)->days();
    ($this->move)('won', ['value' => 500000])->assertOk();
    expect($this->lead->refresh()->won_at->isSameDay(now()))->toBeTrue()->and($this->sent['lead.won'])->toBe(2);
});

it('solo deshace quien lo movió, enseguida y si nadie lo ha movido después', function () {
    $other = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    ($this->move)('contacted')->assertOk();
    ($this->undo)($other)->assertUnprocessable();
    $this->travel(11)->minutes();
    ($this->undo)()->assertUnprocessable();
    ($this->move)('offer')->assertOk();
    ($this->in)(fn () => app(ChangeLeadStage::class)->handle($this->ws, $this->lead->refresh(), 'qualified', 'ai', 'ai'));
    ($this->undo)()->assertUnprocessable();
    expect($this->lead->refresh()->stage)->toBe('qualified');
});

it('un lead calificado que devuelven antes de un minuto no se le avisa a los anuncios', function () {
    Queue::fake([SendLeadConversion::class, SendQualifiedLead::class]);
    ($this->move)('qualified')->assertOk();
    Queue::assertPushed(SendQualifiedLead::class, fn (SendQualifiedLead $job) => $job->delay === ChangeLeadStage::UNDO_SECONDS);
    ($this->undo)()->assertOk();
    ($this->in)(fn () => app()->call([new SendQualifiedLead($this->ws->id, $this->lead->id), 'handle']));
    expect($this->lead->refresh()->getAttribute('qualified_conversion_at'))->toBeNull()
        ->and(($this->in)(fn () => LeadActivity::query()->where('lead_id', $this->lead->id)->where('kind', 'conversion')->exists()))->toBeFalse();
});
