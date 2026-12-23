<?php

use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Agency\Reports\MonthlyReportFacts;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\ImaginaBase\Support\GrowthWriter;
use App\Domain\Intelligence\Ai\Features\AskData\MetricQueryTool;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Actions\ReversePaymentLink;
use App\Domain\Payments\Actions\SettlePaymentLink;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Jobs\SendLeadConversion;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Services\Queries\ServicesKpis;
use App\Domain\Strategies\Support\StrategyResults;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once dirname(__DIR__).'/Api/ApiHelpers.php';

uses(MessagingFixtures::class);

/*
 * Un anticipo suma solo lo que ya pagaron (0.85.0, docs/diseno/anticipos-citas.md §5.3): del lead que ganó un pago cuenta cada pago en
 * su fecha, y el valor del negocio queda para saber cuánto falta. El que ganó el equipo cuenta con su valor el día en que lo ganó. En
 * todas las pantallas es la misma cifra, y un mes cerrado no cambia porque alguien pague después.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota')); // miércoles
    [$this->site] = $this->connectedSite($this->ws);
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
    Queue::fake([SendLeadConversion::class]);
    $this->newLead = fn (array $extra = []): Lead => ($this->in)(fn () => Lead::query()->create($extra + [
        'workspace_id' => $this->ws->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'contact_id' => $this->contact->id, 'stage' => 'qualified', 'owner_id' => $this->owner->id,
        'origin' => 'whatsapp', 'score' => 40, 'temperature' => 'warm', 'score_reasons' => [], 'source' => ['channel' => 'whatsapp'], 'last_activity_at' => now(), 'value_ws' => '500000.00',
    ]));
    $this->lead = ($this->newLead)();
    $this->travel(1)->hours();

    $this->pay = function (string $amount, string $kind = 'payment', array $extra = []): PaymentLink {
        $link = ($this->in)(fn () => PaymentLink::query()->create($extra + ['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'lead_id' => $this->lead->id, 'provider' => 'wompi',
            'kind' => $kind, 'concept' => 'Diseño del logo', 'amount' => $amount, 'currency' => 'COP', 'status' => 'pending', 'expires_at' => now()->addDays(2),
            'url' => 'https://checkout.wompi.co/l/x', 'external_id' => 'x'.Str::random(5), 'created_via' => 'lead']));
        ($this->in)(fn () => app(SettlePaymentLink::class)->handle($link, new GatewayPayment(id: 'tx-'.Str::random(5), status: 'approved', amount: $amount, currency: 'COP', paidAt: now()->toImmutable(), method: 'NEQUI')));
        $this->lead->refresh();

        return $link->refresh();
    };
    $this->refund = function (PaymentLink $link, ?string $part = null): void {
        ($this->in)(fn () => $part === null ? app(ReversePaymentLink::class)->byTeam($link, $this->owner->id) : app(ReversePaymentLink::class)->part($link, $part, $this->owner->id));
        $this->lead->refresh();
    };
    $this->move = function (string $stage, array $more = []): void {
        $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$this->lead->publicId()}/stage", ['stage' => $stage] + $more)->assertOk();
        $this->lead->refresh();
    };
    $this->person = fn (string $name, string $phone): string => ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => $name, 'country' => 'CO',
        'phone' => $phone, 'phone_bidx' => BlindIndex::phone($this->ws->id, $phone)]))->id;
    $this->at = fn (string $local): CarbonImmutable => CarbonImmutable::parse($local, 'America/Bogota');

    /** Lo vendido entre dos fechas: el dinero y cuántas ventas. */
    $this->sold = function (string $from, string $to): array {
        $m = app(MoneyGenerated::class)->forWorkspace($this->ws, ($this->at)($from), ($this->at)($to));

        return [(float) $m['store_total'], $m['store_orders']];
    };
    $this->november = fn (): array => ($this->sold)('2026-11-01', '2026-12-01');
    $this->december = fn (): array => ($this->sold)('2026-12-01', '2027-01-01');

    /** El dinero de los leads del mes en curso en cada pantalla que lo muestra. */
    $this->screens = function (): array {
        Cache::flush();
        $get = fn (string $path) => $this->actingAs($this->owner)->getJson($this->api.$path)->assertOk()->json();
        $from = CarbonImmutable::now('America/Bogota')->startOfMonth()->toDateString();
        $to = CarbonImmutable::now('America/Bogota')->toDateString();
        $results = $get("/services/results?from={$from}&to={$to}");
        $home = $get('/home');
        $team = $get('/leads/team-report');
        $pace = $get('/leads/pace');
        $kpis = $get('/leads/kpis?days=30')['won']['value']; // los últimos 30 días: se resta lo que entró antes de este mes
        $before = ($this->sold)(CarbonImmutable::now('America/Bogota')->subDays(29)->toDateString(), $from)[0];
        $ask = ($this->in)(fn () => app(MetricQueryTool::class, ['workspace' => $this->ws])->run(['metrics' => ['revenue', 'links_revenue', 'won_revenue', 'leads_won_value'], 'dimensions' => [], 'from' => $from, 'to' => $to]))['totales'];
        $monthly = ($this->in)(fn () => app(MonthlyReportFacts::class)->build($this->ws, CarbonImmutable::now('America/Bogota')));
        $period = Period::make('America/Bogota', $from, $to, 'none');

        return array_map('floatval', [
            'Ventas' => $home['money']['store_total'],
            'Inicio, detalle' => array_sum(array_map(fn (array $r) => (float) $r['amount'], $get('/home/detail?metric=sales&period=month')['rows'])),
            'Resultados, valor ganado' => $results['won']['value'],
            'Resultados, tarjeta' => $results['kpis']['won_value']['value'],
            'Resultados, por día' => array_sum(array_map(fn (array $d) => (float) $d['won_value'], $results['leads']['series'])),
            'Resultados, por fuente' => array_sum(array_map(fn (array $d) => (float) $d['won_value'], $results['leads']['by_source'])),
            'Resultados, de dónde salió' => array_sum(array_map(fn (array $g) => (float) $g['value'], $results['attribution']['groups'])),
            'Leads, resultados' => (float) $kpis - $before,
            'Equipo' => $team['totals']['won_value'],
            'Equipo, por asesor' => array_sum(array_map(fn (array $s) => (float) $s['won_value'], $team['sellers'])),
            'Tu ritmo' => $pace['current']['won_value'],
            'Tu ritmo, día a día' => end($pace['days'])['value'],
            'Serie del Inicio' => array_sum(array_map(fn (array $d) => (float) ($d['won_value'] ?? 0), ServicesKpis::daily($this->ws->id, $period))),
            'Informe mensual' => collect($monthly['kpis'])->firstWhere('clave', 'ventas')['valor'],
            'Pregúntale, ventas' => $ask['revenue'],
            'Pregúntale, por partes' => (float) $ask['links_revenue'] + (float) $ask['won_revenue'],
            'Pregúntale, valor ganado' => $ask['leads_won_value'],
        ]);
    };
    $this->everywhere = function (float $value): void {
        $shown = ($this->screens)();
        expect($shown)->toEqual(array_fill_keys(array_keys($shown), $value));
    };
});

it('un anticipo suma lo que ya pagaron, y el resto suma el mes en que entra', function () {
    ($this->pay)('150000.00', 'deposit');
    expect($this->lead->stage)->toBe('won')->and($this->lead->won_by_payment)->toBeTrue()->and($this->lead->value_ws)->toBe('500000.00')
        ->and(($this->november)())->toBe([150000.0, 1]);
    ($this->everywhere)(150000.0);

    // El resto entra en diciembre: noviembre no cambia.
    $this->travelTo(($this->at)('2026-12-03 15:00'));
    ($this->pay)('350000.00');
    expect($this->lead->value_ws)->toBe('500000.00')
        ->and(($this->november)())->toBe([150000.0, 1])->and(($this->december)())->toBe([350000.0, 1])
        // Mirando los dos meses juntos es una sola venta.
        ->and(($this->sold)('2026-11-01', '2027-01-01'))->toBe([500000.0, 1]);
    ($this->everywhere)(350000.0);
    // Se ganó una vez, en noviembre.
    $results = $this->actingAs($this->owner)->getJson("{$this->api}/services/results?from=2026-12-01&to=2026-12-03")->assertOk();
    expect($results->json('won'))->toBe(['count' => 0, 'value' => '350000.00'])
        ->and(collect($results->json('leads.by_source'))->map(fn (array $s) => [$s['channel'], $s['leads'], $s['won'], $s['won_value']])->all())->toBe([['whatsapp', 0, 0, '350000.00']])
        ->and($results->json('attribution.groups.0'))->toMatchArray(['key' => 'chats', 'count' => 1, 'value' => '350000.00']);
});

it('el anticipo y el saldo del mismo mes son una sola venta, en la cifra y en la lista', function () {
    ($this->pay)('150000.00', 'deposit');
    $this->travel(5)->days();
    ($this->pay)('350000.00');
    expect(($this->november)())->toBe([500000.0, 1]);
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/home/detail?metric=sales&period=month")->assertOk();
    expect($detail->json('rows'))->toHaveCount(1)->and((float) $detail->json('rows.0.amount'))->toBe(500000.0)->and($detail->json('total'))->toBe(1)
        ->and($detail->json('parts'))->toBe([['kind' => 'charge', 'total' => '500000.00', 'count' => 1]]);
    // Cada pago, en su día.
    $days = collect(app(MoneyGenerated::class)->series($this->ws, ($this->at)('2026-11-01'), ($this->at)('2026-12-01'), 'day', 'America/Bogota', ['2026-11-18', '2026-11-23']));
    expect($days->map(fn (array $d) => [$d['date'], $d['total'], $d['orders']])->values()->all())->toBe([['2026-11-18', '150000.00', 1], ['2026-11-23', '350000.00', 0]]);
    ($this->everywhere)(500000.0);
});

it('el que ganó el equipo cuenta con su valor el día en que lo ganó, y lo que pague después es parte de esa venta', function () {
    ($this->move)('won', ['value' => 500000]);
    expect($this->lead->won_by_payment)->toBeFalse()->and(($this->november)())->toBe([500000.0, 1]);
    $this->travelTo(($this->at)('2026-12-03 15:00'));
    ($this->pay)('150000.00', 'deposit', ['lead_id' => null]);
    expect($this->lead->won_by_payment)->toBeFalse()->and(($this->november)())->toBe([500000.0, 1])->and(($this->december)())->toBe([0.0, 0]);
    ($this->everywhere)(0.0);
    // Se lo devuelven: lo ganó el equipo, así que sigue ganado y con su valor.
    ($this->refund)(PaymentLink::query()->withoutGlobalScopes()->where('lead_id', $this->lead->id)->sole());
    expect($this->lead->stage)->toBe('won')->and(($this->november)())->toBe([500000.0, 1]);
});

it('si el equipo lo ganó sin decir de cuánto, cuenta lo que pague', function () {
    $this->lead->forceFill(['value_ws' => null])->save();
    ($this->move)('won');
    expect(($this->november)())->toBe([0.0, 1]);
    $this->travelTo(($this->at)('2026-12-03 15:00'));
    ($this->pay)('150000.00', 'deposit', ['lead_id' => null]);
    expect($this->lead->won_by_payment)->toBeTrue()->and($this->lead->value_ws)->toBe('150000.00')
        ->and(($this->november)())->toBe([0.0, 0])->and(($this->december)())->toBe([150000.0, 1]);
    ($this->everywhere)(150000.0);
});

it('devolver el único pago lo saca de las ventas aunque valga más; devolver una parte baja solo eso', function () {
    $first = ($this->pay)('150000.00', 'deposit');
    ($this->refund)($first, '50000');
    expect($this->lead->stage)->toBe('won')->and($this->lead->value_ws)->toBe('500000.00')->and(($this->november)())->toBe([100000.0, 1]);
    ($this->everywhere)(100000.0);

    // Con otro pago vivo sigue ganado.
    $second = ($this->pay)('200000.00');
    ($this->refund)($first);
    expect($this->lead->stage)->toBe('won')->and(($this->november)())->toBe([200000.0, 1]);

    ($this->refund)($second);
    expect($this->lead->stage)->toBe('qualified')->and($this->lead->won_at)->toBeNull()->and($this->lead->won_by_payment)->toBeFalse()
        ->and($this->lead->value_ws)->toBe('500000.00')->and(($this->november)())->toBe([0.0, 0]);
    ($this->everywhere)(0.0);
});

it('sacarlo de ganado, devolverlo o deshacerlo no cambia lo que sumó', function () {
    ($this->pay)('150000.00', 'deposit');
    $this->travel(1)->days();
    ($this->move)('qualified', ['leave_won' => true]);
    expect($this->lead->won_by_payment)->toBeFalse()->and($this->lead->last_win['by_payment'])->toBeTrue()->and(($this->november)())->toBe([150000.0, 1]);
    ($this->move)('won', ['value' => 500000]);
    expect($this->lead->won_by_payment)->toBeTrue()->and(($this->november)())->toBe([150000.0, 1]);
    ($this->everywhere)(150000.0);

    ($this->move)('lost', ['leave_won' => true, 'lost_reason' => 'Precio']);
    expect(($this->november)())->toBe([150000.0, 1]);
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$this->lead->publicId()}/stage/undo")->assertOk();
    $this->lead->refresh();
    expect($this->lead->won_by_payment)->toBeTrue()->and($this->lead->stage)->toBe('won')->and(($this->november)())->toBe([150000.0, 1]);

    // El que ganó el equipo vuelve como estaba: con su valor.
    $hand = $this->lead = ($this->newLead)(['value_ws' => '90000.00', 'contact_id' => ($this->person)('Luis', '+573007654321')]);
    ($this->move)('won', ['value' => 90000]);
    ($this->move)('qualified', ['leave_won' => true]);
    ($this->move)('won', ['value' => 90000]);
    expect($hand->refresh()->won_by_payment)->toBeFalse()->and(($this->november)())->toBe([240000.0, 2]);
});

it('si termina de pagar mientras está fuera de ganado es la misma venta; un pago que no cabe en lo que faltaba es otra', function () {
    ($this->pay)('150000.00', 'deposit');
    $this->travel(1)->days();
    ($this->move)('qualified', ['leave_won' => true]);
    ($this->pay)('350000.00');
    expect($this->lead->refresh()->stage)->toBe('won')->and($this->lead->value_ws)->toBe('500000.00')->and($this->lead->last_win)->toBeNull()
        ->and($this->lead->won_by_payment)->toBeTrue()->and(($this->november)())->toBe([500000.0, 1]);
    ($this->everywhere)(500000.0);

    // Ya había pagado todo: lo que pague ahora es de otra cosa. El lead vale lo nuevo y lo de antes sigue en las ventas, como un cobro.
    ($this->move)('qualified', ['leave_won' => true]);
    ($this->pay)('80000.00');
    expect($this->lead->refresh()->value_ws)->toBe('80000.00')->and(($this->november)()[0])->toBe(580000.0);
});

it('un lead con pagos que el equipo pasa a ganado cuenta lo que pagó', function () {
    // Pagó un anticipo, lo devolvieron a la etapa de antes sin recuerdo de la venta (como en las versiones viejas) y se gana a mano.
    ($this->pay)('150000.00', 'deposit');
    DB::table('leads')->where('id', $this->lead->id)->update(['won_at' => null, 'won_by_payment' => 0, 'last_win' => null, 'stage' => 'qualified']);
    $this->lead->refresh();
    ($this->move)('won', ['value' => 500000]);
    expect($this->lead->won_by_payment)->toBeTrue()->and(($this->november)())->toBe([150000.0, 1]);
});

it('uno creado a mano que se cobró por un chat lo vendió ese chat', function () {
    $this->lead->forceFill(['origin' => 'manual'])->save();
    $chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open',
        'last_message_at' => now(), 'last_inbound_at' => now()]));
    ($this->pay)('150000.00', 'deposit', ['conversation_id' => $chat->id]);
    $money = app(MoneyGenerated::class);
    [$from, $to] = [($this->at)('2026-11-01'), ($this->at)('2026-12-01')];
    $all = $money->forWorkspace($this->ws, $from, $to);
    expect($all['total'])->toBe('150000.00')->and($money->fromConversations($this->ws, $from, $to)['total'])->toBe('150000.00')
        ->and($money->byChannel($this->ws, $from, $to))->toBe([['channel' => 'whatsapp', 'revenue' => '150000.00', 'orders' => 1, 'chats' => '150000.00']])
        ->and($money->listSales($this->ws, $from, $to, 'generated')['total'])->toBe(1)
        ->and($money->servicesSplit($this->ws, $from, $to)['groups']['chats'])->toBe(['count' => 1, 'value' => '150000.00']);

    // Sin chat, no lo trajo la plataforma: es una venta y nada más.
    DB::table('payment_links')->update(['conversation_id' => null]);
    app()->forgetInstance(MoneyGenerated::class);
    $again = app(MoneyGenerated::class)->forWorkspace($this->ws, $from, $to);
    expect([$again['store_total'], $again['total']])->toBe(['150000.00', '0.00']);
});

it('el tablero suma lo vendido en «Ganado» y el valor en las etapas abiertas, y la ficha dice cuánto pagó', function () {
    ($this->newLead)(['value_ws' => '300000.00', 'contact_id' => ($this->person)('Luis', '+573007654321')]);
    ($this->pay)('150000.00', 'deposit');
    $columns = collect($this->actingAs($this->owner)->getJson("{$this->api}/leads/board")->assertOk()->json('columns'))->keyBy('key');
    expect($columns['qualified']['value'])->toBe('300000.00')->and($columns['won']['value'])->toBe('150000.00')
        ->and($columns['won']['leads'][0])->toMatchArray(['value' => '500000.00', 'paid' => '150000.00', 'won_by_payment' => true])
        ->and($columns['qualified']['leads'][0])->toMatchArray(['paid' => null, 'won_by_payment' => false]);
    $this->actingAs($this->owner)->getJson("{$this->api}/leads/{$this->lead->publicId()}")->assertOk()
        ->assertJsonPath('paid', '150000.00')->assertJsonPath('won_by_payment', true)->assertJsonPath('value', '500000.00');
    $this->actingAs($this->owner)->getJson("{$this->api}/services/contacts/{$this->contact->publicId()}")->assertOk()->assertJsonPath('totals.won_value', '150000.00');
});

it('el valor de uno ganado no puede quedar por debajo de lo que ya pagó', function () {
    ($this->pay)('150000.00', 'deposit');
    $patch = fn (mixed $value) => $this->actingAs($this->owner)->patchJson("{$this->api}/leads/{$this->lead->publicId()}", ['value' => $value]);
    $patch(100000)->assertStatus(422)->assertJsonValidationErrors(['value' => 'Ya pagó $150.000']);
    $patch(null)->assertStatus(422);
    $patch(150000)->assertOk();
    $patch(700000)->assertOk()->assertJsonPath('value', '700000.00');
    // Subirlo no cambia las ventas: cuenta lo que ha pagado.
    expect(($this->november)())->toBe([150000.0, 1]);
});

it('por la API y desde Imagina Base tampoco, y la API dice cuánto ha pagado', function () {
    ($this->pay)('150000', 'deposit');
    $id = $this->lead->publicId();
    [$token] = apiToken($this->ws, ['leads:read', 'leads:write']);
    $this->patchJson('/api/v1/leads/'.$id, ['value' => 100000], apiHeaders($token))->assertUnprocessable()->assertJsonPath('error.fields.value.0', 'Ya pagó $150.000: el valor no puede ser menor.');
    $this->patchJson('/api/v1/leads/'.$id, ['value' => null], apiHeaders($token))->assertUnprocessable();
    expect($this->lead->refresh()->value_ws)->toBe('500000.00');
    $this->patchJson('/api/v1/leads/'.$id, ['value' => 600000], apiHeaders($token))->assertOk()->assertJsonPath('data.value', '600000.00')->assertJsonPath('data.paid', '150000.00')->assertJsonPath('data.won_by_payment', true);
    $this->getJson('/api/v1/leads', apiHeaders($token))->assertOk()->assertJsonPath('data.0.paid', '150000.00');

    $written = ($this->in)(fn () => app(GrowthWriter::class)->lead($this->ws, $this->lead->refresh(), ['value' => 90000, 'service' => 'Diseño del logo']));
    expect($this->lead->refresh()->value_ws)->toBe('600000.00')->and($written['rejected'])->toBe(['value']);
    // Uno que no ha pagado nada se puede cambiar sin tope.
    $free = ($this->newLead)();
    $this->patchJson('/api/v1/leads/'.$free->publicId(), ['value' => 1000], apiHeaders($token))->assertOk()->assertJsonPath('data.paid', null)->assertJsonPath('data.won_by_payment', false);
});

it('un pedido que gana el lead cuenta como ese pedido y no suma los pagos dos veces', function () {
    $order = ($this->in)(fn () => Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => '2001', 'number' => '2001', 'contact_id' => $this->contact->id,
        'status' => 'processing', 'is_paid' => true, 'paid_at' => now(), 'currency' => 'COP', 'subtotal' => '180000', 'total' => '180000', 'total_ws' => '180000', 'refunded' => '0.00']));
    $this->lead->forceFill(['stage' => 'won', 'won_at' => now(), 'won_order_id' => $order->id, 'value_ws' => '180000.00'])->save();
    ($this->pay)('50000.00');
    expect($this->lead->won_by_payment)->toBeFalse()->and(($this->november)())->toBe([230000.0, 2]);
});

it('en Estrategias cada pago cuenta en su fecha y la venta, una vez', function () {
    ($this->pay)('150000.00', 'deposit');
    $this->travel(3)->days();
    ($this->pay)('350000.00');
    $this->on = ['service_lead' => [[null, null]]];
    $sum = function (string $from, string $to): array {
        $results = app(StrategyResults::class)->forPeriod($this->ws, ($this->at)($from), ($this->at)($to), $this->on)['strategies'];

        return [array_sum(array_map(fn (array $r) => (float) $r['revenue'], $results)), array_sum(array_column($results, 'orders'))];
    };
    expect($sum('2026-11-01', '2026-12-01'))->toBe([500000.0, 1])->and($sum('2026-11-20', '2026-12-01'))->toBe([350000.0, 1]);
});

it('la actualización marca los que ya había ganado un pago y no toca los demás', function () {
    $links = fn (string $lead, string $paidAt, string $countsIn = 'lead', string $status = 'paid') => DB::table('payment_links')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id,
        'provider' => 'wompi', 'contact_id' => $this->contact->id, 'lead_id' => $lead, 'concept' => 'Logo', 'amount' => 100, 'paid_amount' => 100, 'currency' => 'COP', 'status' => $status, 'paid_at' => $paidAt,
        'counts_in' => $countsIn, 'created_via' => 'lead', 'created_at' => $paidAt, 'updated_at' => $paidAt]);
    $won = fn (array $extra = []): string => ($this->newLead)($extra + ['stage' => 'won', 'won_at' => '2026-11-10 15:00:30'])->id;
    $byPayment = $won();
    $links($byPayment, '2026-11-10 15:00:30');
    $links($byPayment, '2026-11-15 15:00:00');
    $bySlowClock = $won();
    $links($bySlowClock, '2026-11-10 15:01:45');
    $byHand = $won();
    $links($byHand, '2026-11-12 09:00:00');
    $byOrder = $won(['won_order_id' => strtoupper((string) Str::ulid())]);
    $links($byOrder, '2026-11-09 09:00:00');
    $apart = $won();
    $links($apart, '2026-11-09 09:00:00', 'charge');
    $refunded = $won();
    $links($refunded, '2026-11-09 09:00:00', 'lead', 'refunded');
    DB::table('leads')->update(['won_by_payment' => 0, 'updated_at' => '2026-11-01 00:00:00']);

    (require database_path('migrations/2027_11_16_850401_add_won_by_payment_to_leads.php'))->up();

    expect(DB::table('leads')->where('won_by_payment', 1)->pluck('id')->sort()->values()->all())->toBe(collect([$byPayment, $bySlowClock])->sort()->values()->all())
        ->and(DB::table('leads')->where('updated_at', '!=', '2026-11-01 00:00:00')->count())->toBe(0);
});

it('sumar lo vendido busca los pagos de cada lead por su índice, sin depender de las estadísticas de la tabla', function () {
    ($this->pay)('150000.00', 'deposit');
    $query = DB::table('leads')->where('workspace_id', $this->ws->id)->selectRaw('SUM('.LeadMoney::SOLD.') AS sold');
    $links = collect(DB::select('EXPLAIN '.$query->toSql(), $query->getBindings()))->firstWhere('table', 'lm');
    expect($links->key)->toBe('payment_links_ws_lead_idx')->and((float) $query->value('sold'))->toBe(150000.0);
});

it('solo cuenta lo del negocio', function () {
    ($this->pay)('150000.00', 'deposit');
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    DB::table('leads')->insert(['id' => $id = strtoupper((string) Str::ulid()), 'workspace_id' => $other->id, 'contact_id' => $this->contact->id, 'origin' => 'whatsapp', 'stage' => 'won', 'value_ws' => 900000,
        'won_at' => now(), 'won_by_payment' => 1, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('payment_links')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $other->id, 'provider' => 'wompi', 'contact_id' => $this->contact->id, 'lead_id' => $id, 'concept' => 'Otro', 'amount' => 900000,
        'paid_amount' => 900000, 'currency' => 'COP', 'status' => 'paid', 'paid_at' => now(), 'counts_in' => 'lead', 'created_via' => 'lead', 'created_at' => now(), 'updated_at' => now()]);
    // Un pago de otro negocio que apunta a este lead no cuenta aquí.
    DB::table('payment_links')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $other->id, 'provider' => 'wompi', 'contact_id' => $this->contact->id, 'lead_id' => $this->lead->id, 'concept' => 'Otro', 'amount' => 70000,
        'paid_amount' => 70000, 'currency' => 'COP', 'status' => 'paid', 'paid_at' => now(), 'counts_in' => 'lead', 'created_via' => 'lead', 'created_at' => now(), 'updated_at' => now()]);
    ($this->everywhere)(150000.0);
    $range = [($this->at)('2026-11-01'), ($this->at)('2026-12-01')];
    expect((float) LeadMoney::entries($this->ws->id, ...$range)->sum('money.amount'))->toBe(150000.0)
        ->and((float) LeadMoney::entries($other->id, ...$range)->sum('money.amount'))->toBe(900000.0)
        ->and(LeadMoney::paid($this->ws->id, [$this->lead->id, $id]))->toBe([$this->lead->id => '150000.00'])
        ->and((float) DB::table('leads')->where('workspace_id', $this->ws->id)->whereNotNull('won_at')->sum(DB::raw(LeadMoney::SOLD)))->toBe(150000.0);
});
