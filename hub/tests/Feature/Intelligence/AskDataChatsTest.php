<?php

use App\Analytics\Semantic\ActivityMetrics;
use App\Analytics\Semantic\Filters;
use App\Analytics\Semantic\MetricQuery;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Features\AskData\AskYourData;
use App\Domain\Intelligence\Ai\Features\AskData\MetricQueryTool;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Reports\Queries\ChatResults;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * 0.29.0, R8 (docs/revision-modulos-2026-12.md §4.3): «Pregúntale a tus datos» responde sobre los chats, lo vendido desde
 * ellos, los leads y las citas, con las cifras de siempre (las del Inicio y los informes). Solo se parten por fecha.
 */

beforeEach(function () {
    config(['igr.analytics.cache' => false]);
    // Miércoles 18 de noviembre de 2026; la semana que se consulta es la del 9 al 15.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp']);
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->wa = (string) DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->value('id');
    $this->contact = $this->inWs(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana']));
});

function adcAt(string $local): string
{
    return CarbonImmutable::parse($local, 'America/Bogota')->utc()->format('Y-m-d H:i:s');
}

/** Un chat con un mensaje del cliente a esa hora (en Bogotá); devuelve su ID interno. */
function adcChat($test, string $local): string
{
    $contact = $test->inWs(fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Cliente']));
    $id = strtoupper((string) Str::ulid());
    DB::table('conversations')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa,
        'status' => 'open', 'ai_mode' => 'auto', 'last_inbound_at' => adcAt($local), 'created_at' => adcAt($local), 'updated_at' => adcAt($local)]);
    DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'conversation_id' => $id, 'channel_account_id' => $test->wa,
        'channel' => 'whatsapp', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered', 'created_at' => adcAt($local), 'updated_at' => adcAt($local)]);

    return $id;
}

function adcOrder($test, int $amount, string $local, array $cols = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('orders')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => (string) Str::uuid(),
        'contact_id' => $test->contact->id, 'status' => 'processing', 'is_paid' => true, 'paid_at' => adcAt($local), 'currency' => 'COP', 'total' => $amount,
        'total_ws' => $amount, 'created_at' => adcAt($local), 'updated_at' => adcAt($local)]);

    return $id;
}

/** Un pedido que cerró la IA: el carrito lo armó el agente en ese chat. */
function adcAiSale($test, string $conversation, int $amount, string $local): void
{
    $cart = strtoupper((string) Str::ulid());
    DB::table('carts')->insert(['id' => $cart, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'token' => Str::random(20), 'status' => 'converted',
        'order_id' => adcOrder($test, $amount, $local), 'last_activity_at' => adcAt($local), 'created_at' => adcAt($local), 'updated_at' => adcAt($local)]);
    DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'conversation_id' => $conversation,
        'mode' => 'auto', 'status' => 'replied', 'is_test' => false, 'cart_id' => $cart, 'created_at' => adcAt($local), 'updated_at' => adcAt($local)]);
}

function adcLead($test, string $created, string $stage = 'new', ?string $won = null, ?int $value = null, string $origin = 'form'): void
{
    DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'stage' => $stage,
        'origin' => $origin, 'value_ws' => $value, 'won_at' => $won !== null ? adcAt($won) : null, 'created_at' => adcAt($created), 'updated_at' => adcAt($created)]);
}

function adcAppointment($test, string $created, string $starts, string $status): void
{
    DB::table('appointments')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id,
        'service_id' => strtoupper((string) Str::ulid()), 'starts_at' => adcAt($starts), 'ends_at' => adcAt($starts.' +1 hour'), 'status' => $status,
        'created_at' => adcAt($created), 'updated_at' => adcAt($created)]);
}

/**
 * La semana del 9 al 15: la IA vende $70.000 (martes) y $20.000 (jueves a las 11:30 de la noche, viernes en UTC), el
 * equipo $30.000 con un enlace del chat, y se gana un lead que llegó por WhatsApp ($40.000) y otro de un formulario
 * ($15.000). La tienda sola vende $900.000. Dos leads nuevos (uno el domingo a las 11 de la noche) y citas de cada estado.
 */
function adcSeed($test): void
{
    $a = adcChat($test, '2026-11-10 11:00');
    adcAiSale($test, $a, 70000, '2026-11-10 12:00');
    $b = adcChat($test, '2026-11-11 09:00');
    $msg = strtoupper((string) Str::ulid());
    DB::table('messages')->insert(['id' => $msg, 'workspace_id' => $test->ws->id, 'conversation_id' => $b, 'channel' => 'whatsapp', 'direction' => 'out',
        'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered', 'created_at' => adcAt('2026-11-11 09:05'), 'updated_at' => adcAt('2026-11-11 09:05')]);
    adcOrder($test, 30000, '2026-11-12 10:00', ['attributed_message_id' => $msg]);
    $c = adcChat($test, '2026-11-12 22:00');
    adcAiSale($test, $c, 20000, '2026-11-12 23:30');
    adcOrder($test, 900000, '2026-11-13 15:00');
    adcChat($test, '2026-11-08 20:00');                                        // antes de la semana

    adcLead($test, '2026-11-01 10:00', 'won', '2026-11-13 16:00', 40000, 'whatsapp');
    adcLead($test, '2026-11-02 10:00', 'won', '2026-11-14 11:00', 15000);
    adcLead($test, '2026-11-10 08:00');
    adcLead($test, '2026-11-15 23:00');
    adcLead($test, '2026-11-16 08:00');                                        // después

    adcAppointment($test, '2026-11-10 09:00', '2026-11-20 10:00', 'booked');
    adcAppointment($test, '2026-11-01 09:00', '2026-11-11 10:00', 'completed');
    adcAppointment($test, '2026-11-01 09:00', '2026-11-12 10:00', 'no_show');
    adcAppointment($test, '2026-11-02 09:00', '2026-11-13 10:00', 'cancelled');
}

function adcRun($test, array $metrics, array $dimensions = [], string $granularity = 'day'): array
{
    $period = Period::make('America/Bogota', '2026-11-09', '2026-11-15', 'none', $granularity);

    return app(CurrentWorkspace::class)->run($test->ws, fn () => app(MetricQueryRunner::class)->run($test->ws, new MetricQuery($metrics, $dimensions, $period, new Filters)));
}

it('da lo vendido desde los chats, los chats, los leads y las citas de la semana con las cifras del Inicio y los informes', function () {
    adcSeed($this);
    $all = ['chats', 'chat_sales', 'chat_orders', 'ai_chat_sales'];
    $res = adcRun($this, $all);

    expect($res['totals'])->toBe(['chats' => 3, 'chat_sales' => 160000.0, 'chat_orders' => 4, 'ai_chat_sales' => 90000.0]);
    expect(adcRun($this, ['team_chat_sales', 'leads_new', 'leads_won', 'leads_won_value'])['totals'])
        ->toBe(['team_chat_sales' => 30000.0, 'leads_new' => 2, 'leads_won' => 2, 'leads_won_value' => 55000.0]);
    expect(adcRun($this, ['appointments_booked', 'appointments_completed', 'appointments_no_show'])['totals'])
        ->toBe(['appointments_booked' => 1, 'appointments_completed' => 1, 'appointments_no_show' => 1]);

    // Las mismas cifras de MoneyGenerated y de los informes, no otra cuenta.
    $from = CarbonImmutable::parse('2026-11-09', 'America/Bogota');
    $money = app(MoneyGenerated::class)->fromConversations($this->ws, $from, $from->addWeek());
    $figures = app(ChatResults::class)->figures($this->ws, $from, $from->addWeek());
    expect($res['totals']['chat_sales'])->toBe((float) $money['total'])
        ->and($res['totals']['chats'])->toBe($figures['chats'])
        ->and($res['totals']['ai_chat_sales'])->toBe((float) $figures['vendido_por_la_ia']);
});

it('se parte por día en la zona del negocio y se puede pedir junto con las ventas', function () {
    adcSeed($this);
    $res = adcRun($this, ['revenue', 'chat_sales', 'chats', 'leads_new'], ['date']);
    $byDay = collect($res['rows'])->keyBy('date');

    expect($res['rows'])->toHaveCount(7)
        ->and($byDay['2026-11-10'])->toBe(['date' => '2026-11-10', 'revenue' => 70000.0, 'chat_sales' => 70000.0, 'chats' => 1, 'leads_new' => 1])
        // La venta de las 11:30 de la noche del jueves es del jueves, aunque en UTC ya sea viernes.
        ->and($byDay['2026-11-12'])->toMatchArray(['chat_sales' => 50000.0, 'chats' => 1])
        // Las ventas del negocio incluyen al cliente ganado sin pedido, igual que «Dinero generado» (0.76.0).
        ->and($byDay['2026-11-13'])->toMatchArray(['revenue' => 940000.0, 'chat_sales' => 40000.0, 'chats' => 0])
        ->and($byDay['2026-11-15'])->toMatchArray(['leads_new' => 1, 'chat_sales' => 0.0])
        ->and($res['totals'])->toMatchArray(['chat_sales' => 160000.0, 'chats' => 3, 'leads_new' => 2]);

    // Por semana: una sola fila que empieza el lunes.
    $week = adcRun($this, ['chat_sales', 'appointments_completed'], ['date'], 'week');
    expect($week['rows'])->toBe([['date' => '2026-11-09', 'chat_sales' => 160000.0, 'appointments_completed' => 1]]);
});

it('no se parten por canal, dispositivo ni ciudad: la consulta lo dice y el modelo puede corregir', function () {
    $period = Period::make('America/Bogota', '2026-11-09', '2026-11-15', 'none');
    expect(fn () => new MetricQuery(['chat_sales'], ['channel'], $period, new Filters))
        ->toThrow(InvalidArgumentException::class, 'solo se parten por fecha');
    expect(fn () => new MetricQuery(['leads_won'], [], $period, new Filters(city: 'Manizales')))
        ->toThrow(InvalidArgumentException::class, 'no se filtran');
    expect(fn () => MetricQueryTool::normalize(['metrics' => ['revenue', 'chats'], 'dimensions' => ['city'], 'from' => '2026-11-09', 'to' => '2026-11-15']))
        ->toThrow(InvalidArgumentException::class, 'solo se parten por fecha');

    // Los filtros que el modelo mande por costumbre se ignoran en lugar de fallar.
    $q = MetricQueryTool::normalize(['metrics' => ['chats'], 'dimensions' => ['date'], 'from' => '2026-11-09', 'to' => '2026-11-15', 'channel' => 'whatsapp', 'city' => 'Pereira', 'device' => 'mobile']);
    expect([$q['channel'], $q['city'], $q['device']])->toBe([null, null, null]);

    // El tablero responde 422 con el motivo.
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/analytics/query?metrics=chats&dimensions=channel&from=2026-11-09&to=2026-11-15")
        ->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, 'solo se parten por fecha'));
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/analytics/query?metrics=chats,chat_sales&dimensions=date&from=2026-11-09&to=2026-11-15")->assertOk();
});

it('«Pregúntale a tus datos» responde cuánto se vendió desde los chats con la cifra de la consulta', function () {
    adcSeed($this);
    $input = ['metrics' => ['chat_sales', 'ai_chat_sales'], 'dimensions' => [], 'from' => '2026-11-09', 'to' => '2026-11-15', 'compare' => 'none', 'granularity' => 'auto',
        'channel' => null, 'device' => null, 'city' => null, 'limit' => 50];
    $answer = 'La semana pasada vendiste '.Money::format(160000, 'COP').' desde los chats; la IA cerró '.Money::format(90000, 'COP').'.';
    $ai = FakeAiGateway::install()->callTool('run_metric_query', $input)->reply($answer);

    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/ai/ask", ['question' => '¿Cuánto vendí por los chats la semana pasada?'])->assertCreated();
    expect($res->json('status'))->toBe('answered')->and($res->json('source'))->toBe('ai')->and($res->json('answer'))->toBe($answer)
        ->and($res->json('result.totals'))->toBe(['chat_sales' => 160000, 'ai_chat_sales' => 90000])
        ->and(collect($res->json('result.columns'))->pluck('label')->all())->toContain('Ventas desde los chats');

    // El modelo sabe que existen y cómo se piden.
    expect(AskYourData::system())->toContain('chat_sales (Ventas desde los chats, money)')->toContain('leads_won')->toContain('appointments_no_show')
        ->toContain('solo se parten por fecha')
        ->and(MetricQueryTool::schema()['properties']['metrics']['items']['enum'])->toContain('chats', 'leads_new', 'appointments_booked');
    expect($ai->requests)->toHaveCount(1);
});

it('sin chats, leads ni citas da ceros (nunca un error)', function () {
    $res = adcRun($this, ['chats', 'chat_sales', 'leads_won_value', 'appointments_booked'], ['date']);
    expect($res['totals'])->toBe(['chats' => 0, 'chat_sales' => 0.0, 'leads_won_value' => 0.0, 'appointments_booked' => 0])
        ->and($res['rows'])->toHaveCount(7)
        ->and((new ActivityMetrics)->rows($this->ws, new MetricQuery(['chats'], [], Period::make('America/Bogota', '2026-11-09', '2026-11-15', 'none'), new Filters),
            Period::make('America/Bogota', '2026-11-09', '2026-11-15', 'none'), ['chats']))->toBe([['chats' => 0]]);
});
