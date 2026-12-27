<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Agency\Reports\MonthlyReportFacts;
use App\Domain\Agency\Reports\MonthlyReports;
use App\Domain\Agency\Reports\MonthlyReportSummary;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Features\Analyst\WeeklyAnalyst;
use App\Domain\Intelligence\Ai\Features\Analyst\WeeklyFacts;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Reports\Mail\WeeklyReportMail;
use App\Domain\Reports\Queries\ChatResults;
use App\Domain\Reports\WeeklyReport;
use App\Domain\Workspaces\Contracts\Branding;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * 0.29.0, R3 (docs/revision-modulos-2026-12.md §4.3): el informe semanal y el reporte mensual dicen la métrica que guía,
 * lo vendido desde los chats (la IA y el equipo), los chats, los que atendió y resolvió sola la IA y el tiempo ahorrado,
 * con las mismas cifras del Inicio. Un negocio sin chats recibe su informe de siempre, sin bloques vacíos.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    FakeAiGateway::install()->failWith('provider');
    Storage::fake('local');
    // Miércoles 18 de noviembre de 2026: la semana del informe es la del 9 al 15 y el mes, noviembre.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp']);
    $this->wa = (string) DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->value('id');
});

/** Un chat con un mensaje del cliente en `$at`; devuelve su ID interno. */
function chrChat($test, CarbonImmutable $at): string
{
    $contact = $test->inWs(fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Cliente', 'phone' => '+57300'.random_int(1000000, 9999999)]));
    $id = strtoupper((string) Str::ulid());
    DB::table('conversations')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa, 'status' => 'open', 'ai_mode' => 'auto',
        'last_inbound_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
    DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'conversation_id' => $id, 'channel_account_id' => $test->wa,
        'channel' => 'whatsapp', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered', 'created_at' => $at, 'updated_at' => $at]);

    return $id;
}

function chrTurn($test, string $conversation, string $status, CarbonImmutable $at, array $cols = []): void
{
    DB::table('ai_agent_turns')->insert($cols + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'conversation_id' => $conversation,
        'mode' => 'auto', 'status' => $status, 'is_test' => false, 'created_at' => $at, 'updated_at' => $at]);
}

function chrOrder($test, int $amount, CarbonImmutable $at, array $cols = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('orders')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => (string) Str::uuid(),
        'status' => 'processing', 'is_paid' => true, 'paid_at' => $at, 'currency' => 'COP', 'total' => $amount, 'total_ws' => $amount, 'created_at' => $at, 'updated_at' => $at]);

    return $id;
}

/** Un pedido que cerró la IA: el carrito lo armó el agente en ese chat. */
function chrAiSale($test, string $conversation, int $amount, CarbonImmutable $at): void
{
    $cart = strtoupper((string) Str::ulid());
    DB::table('carts')->insert(['id' => $cart, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'token' => Str::random(20), 'status' => 'converted',
        'order_id' => chrOrder($test, $amount, $at), 'last_activity_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
    chrTurn($test, $conversation, 'replied', $at, ['cart_id' => $cart]);
}

/**
 * La semana del 9 al 15: un chat que cerró la IA ($70.000) y otro que pasó al equipo, que vendió $30.000 con un enlace
 * del chat. La semana anterior, la IA vendió $50.000. Una venta de la tienda sola no cuenta.
 */
function chrSeed($test): void
{
    $mon = CarbonImmutable::parse('2026-11-10 11:00', 'America/Bogota');
    $a = chrChat($test, $mon);
    chrAiSale($test, $a, 70000, $mon->addHour());
    $b = chrChat($test, $mon->addDay());
    chrTurn($test, $b, 'handoff', $mon->addDay());
    $msg = strtoupper((string) Str::ulid());
    DB::table('messages')->insert(['id' => $msg, 'workspace_id' => $test->ws->id, 'conversation_id' => $b, 'channel' => 'whatsapp', 'direction' => 'out',
        'kind' => 'service', 'source_type' => 'inbox', 'created_at' => $mon->addDay(), 'updated_at' => $mon->addDay()]);
    chrOrder($test, 30000, $mon->addDays(2), ['attributed_message_id' => $msg]);
    chrOrder($test, 900000, $mon);                                                     // la tienda sola
    $before = CarbonImmutable::parse('2026-11-03 15:00', 'America/Bogota');
    chrAiSale($test, chrChat($test, $before), 50000, $before);
}

it('el informe semanal dice lo vendido por chat, los chats, lo que hizo la IA y el tiempo ahorrado, con la semana anterior', function () {
    chrSeed($this);
    $week = WeeklyReport::lastWeekStart($this->ws);
    $facts = app(WeeklyReport::class)->facts($this->ws, $week);

    expect($week->toDateString())->toBe('2026-11-09')
        ->and($facts['chats']['actual'])->toBe([
            'vendido' => 100000.0, 'vendido_por_la_ia' => 70000.0, 'vendido_por_el_equipo' => 30000.0, 'negocios_cerrados_por_chat' => 0.0,
            'ventas' => 2, 'chats' => 2, 'atendidos_por_la_ia' => 2, 'resueltos_por_la_ia' => 1, 'respuestas_de_la_ia' => 1,
            'minutos_ahorrados' => 1, 'horas_ahorradas' => 0.0,
        ])
        ->and($facts['chats']['anterior'])->toMatchArray(['vendido' => 50000.0, 'vendido_por_la_ia' => 50000.0, 'chats' => 1, 'atendidos_por_la_ia' => 1])
        ->and($facts['chats']['cambio_vendido_pct'])->toBe(100.0);

    // Es la cifra de MoneyGenerated para esa semana: no se recalcula.
    $money = app(MoneyGenerated::class)->fromConversations($this->ws, $week, $week->addWeek());
    expect($facts['chats']['actual']['vendido'])->toBe((float) $money['total']);

    // El correo la pone primero, después de las cifras de la tienda.
    $html = (new WeeklyReportMail($facts, 'Ana Dueña'))->render();
    expect($html)->toContain('Lo que vendiste por tus chats')
        ->and($html)->toContain(Money::format(100000, 'COP'))
        ->and($html)->toContain('la IA '.Money::format(70000, 'COP').' y tu equipo '.Money::format(30000, 'COP'))
        ->and($html)->toContain('2 chats con mensajes de tus clientes')
        ->and($html)->toContain('la IA atendió 2 y resolvió sola 1')
        ->and(strpos($html, 'Lo que vendiste por tus chats'))->toBeLessThan(strpos($html, 'Qué hacer esta semana'));
});

it('el analista semanal recibe lo de los chats como hechos y su texto sin IA empieza por ahí', function () {
    chrSeed($this);
    $week = WeeklyReport::lastWeekStart($this->ws);
    $facts = app(WeeklyFacts::class)->build($this->ws, $week);

    expect($facts['conversaciones']['semana']['vendido'])->toBe(100000.0)
        ->and($facts['conversaciones']['semana_anterior']['vendido'])->toBe(50000.0)
        ->and($facts['conversaciones']['cambio_vendido_pct'])->toBe(100.0)
        ->and(WeeklyAnalyst::system())->toContain('«conversaciones»');

    $text = WeeklyAnalyst::template($facts);
    expect($text)->toContain('Vendido por tus chats')->and($text)->toContain(Money::format(100000, 'COP'))
        ->and(explode("\n", $text)[2])->toStartWith('- **Vendido por tus chats**');

    // Con IA, una cifra de los chats que está en los hechos pasa la validación.
    FakeAiGateway::install()->replyJson([
        'resumen' => 'Desde tus chats vendiste '.Money::format(100000, 'COP').', el doble que la semana anterior.',
        'por_que' => 'La IA cerró '.Money::format(70000, 'COP').'.',
        'acciones' => [
            ['titulo' => 'Revisa tus chats', 'detalle' => 'Responde lo pendiente.', 'tipo' => 'ruta', 'destino' => 'bandeja'],
            ['titulo' => 'Mira a tus clientes en riesgo', 'detalle' => 'Prepara una campaña.', 'tipo' => 'ruta', 'destino' => 'analitica/clientes'],
            ['titulo' => 'Revisa los hallazgos', 'detalle' => 'Hay oportunidades.', 'tipo' => 'ruta', 'destino' => 'hallazgos'],
        ],
    ]);
    $report = app(WeeklyAnalyst::class)->handle($this->ws, $week, true);
    expect($report->source)->toBe('ai')->and($report->body_markdown)->toContain(Money::format(100000, 'COP'));
});

it('las cifras del informe son las del Inicio: ventas por chat, chats, atendidos, resueltos y tiempo ahorrado del mes', function () {
    chrSeed($this);
    [$from, $to] = MoneyGenerated::month($this->ws);
    $mine = app(ChatResults::class)->figures($this->ws, $from, $to);
    $home = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json('conversations');

    expect($mine['vendido'])->toBe((float) $home['sales']['total'])
        ->and($mine['vendido_por_la_ia'])->toBe((float) $home['sales']['ai']['revenue'])
        ->and($mine['vendido_por_el_equipo'])->toBe((float) $home['sales']['team']['revenue'])
        ->and($mine['ventas'])->toBe($home['sales']['orders'])
        ->and($mine['chats'])->toBe($home['funnel']['chats'])
        ->and($mine['atendidos_por_la_ia'])->toBe($home['funnel']['attended'])
        ->and($mine['resueltos_por_la_ia'])->toBe($home['funnel']['resolved_alone'])
        ->and($mine['minutos_ahorrados'])->toBe($home['time_saved']['minutes'])
        ->and($mine['vendido'])->toBe(150000.0);

    // El reporte mensual del mes en curso dice lo mismo.
    $monthly = app(MonthlyReportFacts::class)->build($this->ws, $from);
    expect($monthly['conversaciones']['mes'])->toBe($mine);
});

it('el reporte mensual lleva lo de los chats en los hechos, en su texto sin IA y en el PDF', function () {
    chrSeed($this);
    $report = app(MonthlyReports::class)->generate($this->ws, CarbonImmutable::now('America/Bogota'));
    $facts = $report->facts;

    expect($facts['conversaciones']['mes']['vendido'])->toEqual(150000)
        ->and($facts['conversaciones']['mes_anterior']['vendido'])->toEqual(0)
        ->and($facts['conversaciones']['cambio_vendido_pct'])->toBeNull()
        ->and($report->summary)->toContain('Por tus chats se vendieron '.Money::format(150000, 'COP').': ')
        ->and(MonthlyReportSummary::system())->toContain('«conversaciones»')
        ->and(json_encode($facts))->not->toContain('@');

    $html = view('agency.monthly-report-pdf', ['report' => $report, 'facts' => $facts, 'brand' => app(Branding::class)->for($this->ws),
        'logo' => null, 'barColor' => '#4F46E5', 'lang' => 'es'])->render();
    expect($html)->toContain('Ventas por tus chats')->and($html)->toContain('La IA atendió 3 y resolvió sola 2')->toContain('Quién lo logró');
});

it('quién logró lo vendido por los chats son solo las partes que hay, también los clientes ganados', function () {
    $of = fn (float $ai, float $team, float $won) => ChatResults::parts(['vendido_por_la_ia' => $ai, 'vendido_por_el_equipo' => $team, 'negocios_cerrados_por_chat' => $won]);
    expect($of(0, 0, 0))->toBe([])
        ->and($of(0, 0, 900.0))->toBe([['key' => 'negocios_cerrados_por_chat', 'who' => 'Clientes ganados', 'amount' => 900.0]])
        ->and(array_column($of(5, 6, 7), 'who'))->toBe(['La IA', 'Tu equipo', 'Clientes ganados']);

    $facts = ['mes' => 'noviembre de 2026', 'moneda' => 'COP', 'dinero_generado' => ['total' => 24570000, 'pedidos' => 5, 'por_modulo' => []],
        'conversaciones' => ['mes' => ['vendido' => 24570000, 'vendido_por_la_ia' => 0, 'vendido_por_el_equipo' => 0, 'negocios_cerrados_por_chat' => 24570000]]];
    expect(MonthlyReportSummary::template($facts))->toContain('Por tus chats se vendieron '.Money::format(24570000, 'COP').', en clientes ganados.');
    $facts['conversaciones']['mes'] = ['vendido' => 300, 'vendido_por_la_ia' => 100, 'vendido_por_el_equipo' => 200];
    expect(MonthlyReportSummary::template($facts))->toContain(': la IA '.Money::format(100, 'COP').' y tu equipo '.Money::format(200, 'COP').'.');
});

it('una tienda sin chats recibe su informe de siempre, sin bloques vacíos', function () {
    chrOrder($this, 900000, CarbonImmutable::parse('2026-11-10 11:00', 'America/Bogota'));
    $week = WeeklyReport::lastWeekStart($this->ws);
    $facts = app(WeeklyReport::class)->facts($this->ws, $week);

    expect($facts['chats'])->toBeNull()
        ->and(app(WeeklyFacts::class)->build($this->ws, $week, $facts))->not->toHaveKey('conversaciones')
        ->and((new WeeklyReportMail($facts, 'Ana'))->render())->not->toContain('Lo que vendiste por tus chats')
        ->and(app(MonthlyReportFacts::class)->build($this->ws, CarbonImmutable::now('America/Bogota')))->not->toHaveKey('conversaciones');
});

it('el tiempo ahorrado se dice en horas y minutos', function () {
    expect(ChatResults::duration(45))->toBe('45 min')
        ->and(ChatResults::duration(60))->toBe('1 h')
        ->and(ChatResults::duration(135))->toBe('2 h 15 min');
});
