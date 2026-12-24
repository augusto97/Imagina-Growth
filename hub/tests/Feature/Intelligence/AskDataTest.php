<?php

use App\Analytics\Ch;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Features\AskData\DataUnavailable;
use App\Domain\Intelligence\Ai\Features\AskData\MetricQueryTool;
use App\Domain\Intelligence\Ai\Features\AskData\QuickQuestions;
use App\Domain\Intelligence\Ai\Features\AskData\SavedPeriod;
use App\Domain\Intelligence\Ai\Features\Models\AskDataQuery;
use App\Domain\Intelligence\Ai\Features\Summaries\ProfileSummary;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Reports\WeeklyReport;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Dates\CalendarDays;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->artisan('igr:seed-demo', ['--customers' => 30, '--orders' => 150, '--process' => true, '--browsing-months' => 1])->assertSuccessful();
    $this->ws = Workspace::query()->where('name', 'Pinturas Demo')->firstOrFail();
    $this->owner = $this->addMember($this->ws, WorkspaceRole::Owner, true);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $week = WeeklyReport::lastWeekStart($this->ws);
    $this->input = ['metrics' => ['revenue', 'orders'], 'dimensions' => ['date'], 'from' => $week->subWeeks(3)->toDateString(), 'to' => $week->addDays(6)->toDateString(),
        'compare' => 'previous', 'granularity' => 'week', 'channel' => null, 'device' => null, 'city' => null, 'limit' => 50];
});

/** Lo que devolvería la consulta, para que la respuesta simulada cite cifras reales. */
function analystTotals($test, array $input): array
{
    $tool = new MetricQueryTool($test->ws, app(MetricQueryRunner::class));

    return app(CurrentWorkspace::class)->run($test->ws, fn () => $tool->run($input))['totales'];
}

it('responde con la consulta que armó el modelo: cifras de los resultados, tabla y gráfico de línea', function () {
    $totals = analystTotals($this, $this->input);
    $answer = 'En esas 4 semanas vendiste '.Money::format($totals['revenue'], 'COP').' en '.$totals['orders'].' pedidos.';
    $ai = FakeAiGateway::install()->callTool('run_metric_query', $this->input)->reply($answer);

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask", ['question' => '¿Cuánto vendí en las últimas 4 semanas, por semana?'])->assertCreated();
    expect($res->json('status'))->toBe('answered')->and($res->json('answer'))->toBe($answer)->and($res->json('source'))->toBe('ai')
        ->and($res->json('result.visual'))->toBe('line')
        ->and($res->json('result.columns.0.key'))->toBe('date')
        ->and($res->json('result.totals.orders'))->toBe($totals['orders'])
        ->and($res->json('query.metrics'))->toBe(['revenue', 'orders'])
        ->and($ai->requests[0]['tools'])->toBe(['run_metric_query'])
        ->and($ai->requests[0]['request']->messages[0]['content'])->toContain('Hoy es');
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/ask")->assertOk()->assertJsonCount(1, 'data');
});

it('una métrica que no existe vuelve al modelo como error y la pregunta queda sin respuesta inventada', function () {
    FakeAiGateway::install()->callTool('run_metric_query', ['metrics' => ['ganancias']] + $this->input)
        ->reply('No tengo una métrica de ganancias; puedo mostrarte ventas netas.');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask", ['question' => '¿Cuál fue mi ganancia?'])->assertCreated();
    expect($res->json('status'))->toBe('unsupported')->and($res->json('result'))->toBeNull()->and($res->json('answer'))->toContain('ventas netas');
    $q = app(CurrentWorkspace::class)->run($this->ws, fn () => AskDataQuery::query()->firstOrFail());
    expect($q->query)->toBeNull();
});

it('si la respuesta inventa cifras se corrige una vez y luego responde la plantilla con los totales reales', function () {
    $totals = analystTotals($this, $this->input);
    $ai = FakeAiGateway::install()->callTool('run_metric_query', $this->input)->reply('Vendiste $999.999.999.')->reply('Fueron 98.765 pedidos.');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask", ['question' => '¿Cuánto vendí?'])->assertCreated();
    expect($res->json('source'))->toBe('fallback')->and($res->json('status'))->toBe('answered')
        ->and($res->json('answer'))->toContain(Money::format($totals['revenue'], 'COP'))->not->toContain('999.999.999')
        ->and($ai->requests)->toHaveCount(2)
        ->and(end($ai->requests)['request']->messages)->toHaveCount(3);
});

it('guarda como segmento lo que habla de clientes y fija consultas en Inteligencia; el visor no pregunta', function () {
    $input = ['metrics' => ['orders'], 'dimensions' => [], 'city' => 'Manizales'] + $this->input;
    $totals = analystTotals($this, $input);
    FakeAiGateway::install()->callTool('run_metric_query', $input)->reply('En Manizales hubo '.$totals['orders'].' pedidos.');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask", ['question' => 'Pedidos de Manizales'])->assertCreated();
    expect($res->json('result.segment_available'))->toBeTrue();
    $id = $res->json('id');

    $saved = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/{$id}/save", ['as' => 'segment', 'name' => 'Compradores de Manizales'])->assertOk();
    $segment = app(CurrentWorkspace::class)->run($this->ws, fn () => Segment::query()->where('name', 'Compradores de Manizales')->firstOrFail());
    expect($saved->json('segment_id'))->toBe($segment->publicId())
        ->and(json_encode($segment->definition))->toContain('Manizales')->toContain('orders_count');

    $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/{$id}/save", ['as' => 'dashboard'])->assertOk();
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/saved")->assertOk()->assertJsonCount(1, 'data');
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/ask/{$id}/run")->assertOk()->assertJsonPath('result.totals.orders', $totals['orders']);

    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->postJson("{$this->api}/ai/ask", ['question' => 'Hola'])->assertForbidden();
    $this->actingAs($viewer)->getJson("{$this->api}/ai/saved")->assertOk();
    $other = $this->workspaceFor($stranger = $this->userWith2fa(), 'Otra tienda');
    $this->actingAs($stranger)->getJson("/api/w/{$other->publicId()}/ai/ask/{$id}/run")->assertNotFound();
});

it('guardar como grupo una pregunta fijada no la quita de las fijadas (0.84.0)', function () {
    $input = ['metrics' => ['orders'], 'dimensions' => [], 'city' => 'Manizales'] + $this->input;
    $totals = analystTotals($this, $input);
    FakeAiGateway::install()->callTool('run_metric_query', $input)->reply('En Manizales hubo '.$totals['orders'].' pedidos.');
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask", ['question' => 'Pedidos de Manizales'])->assertCreated()
        ->assertJsonPath('pinned', false)->assertJsonPath('segment_saved', false)->json('id');

    $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/{$id}/save", ['as' => 'dashboard'])->assertOk()->assertJsonPath('pinned', true);
    $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/{$id}/save", ['as' => 'segment', 'name' => 'Compradores de Manizales'])->assertOk()
        ->assertJsonPath('pinned', true)->assertJsonPath('segment_saved', true);
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/saved")->assertOk()->assertJsonCount(1, 'data');

    // Quitarla de las fijadas deja el grupo creado, y no se ofrece crearlo otra vez.
    $this->actingAs($this->owner)->deleteJson("{$this->api}/ai/ask/{$id}/saved")->assertOk()->assertJsonPath('pinned', false)->assertJsonPath('segment_saved', true);
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/saved")->assertOk()->assertJsonCount(0, 'data');
});

it('si los datos no responden, lo dice y deja preguntar otra vez en lugar de culpar a la pregunta (0.84.0)', function () {
    $visits = ['metrics' => ['sessions'], 'dimensions' => []] + $this->input;
    [$url, $down] = [config('igr.clickhouse.url'), function (?string $url) {
        config(['igr.clickhouse.url' => $url ?? 'http://127.0.0.1:1']);
        app()->forgetInstance(Ch::class);
        app()->forgetInstance(MetricQueryRunner::class);
    }];
    $down(null);
    FakeAiGateway::install()->callTool('run_metric_query', $visits)->reply('No puedo consultar eso.');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask", ['question' => '¿Cuántas visitas tuve?'])->assertCreated();
    expect($res->json('status'))->toBe('failed')->and($res->json('retryable'))->toBeTrue()->and($res->json('fallback_reason'))->toBe('data')
        ->and($res->json('answer'))->toStartWith('Tu pregunta está bien')->toContain('en un momento')->not->toContain('No pude responder eso');

    // A la IA no le llega el error técnico (la consulta y la dirección de la base), sino qué decir.
    $tool = new MetricQueryTool($this->ws, app(MetricQueryRunner::class));
    try {
        app(CurrentWorkspace::class)->run($this->ws, fn () => $tool->run($visits));
        $error = '';
    } catch (DataUnavailable $e) {
        $error = $e->getMessage();
    }
    expect($error)->toContain('no respondieron')->not->toContain('127.0.0.1')->not->toContain('SELECT');

    // Una pregunta rápida y una fijada, igual: con palabras y sin «Server Error».
    $this->ws->forceFill(['vertical' => 'health'])->save();
    $quick = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/quick", ['key' => 'visits_by_channel'])->assertCreated();
    expect($quick->json('status'))->toBe('failed')->and($quick->json('answer'))->toStartWith('Tu pregunta está bien')->and($quick->json('retryable'))->toBeTrue();
    $down($url);
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/quick", ['key' => 'visits_by_channel'])->assertCreated()->assertJsonPath('status', 'answered')->json('id');
    $down(null);
    $this->travel(20)->minutes();   // sin la respuesta que quedó en caché
    Cache::flush();
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/ask/{$id}/run")->assertStatus(503)
        ->assertJsonPath('message', 'Tus datos no respondieron esta vez. Vuelve a intentarlo en un momento.');
    $down($url);
});

it('sin IA disponible responde que no está y no llama a nada', function () {
    $ai = FakeAiGateway::install();
    $ai->enabled = false;
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask", ['question' => '¿Cuánto vendí?'])->assertCreated();
    expect($res->json('status'))->toBe('failed')->and($res->json('answer'))->toContain('Falta conectar tu clave de IA')->and($ai->requests)->toBe([]);
    // La pantalla lo sabe antes de preguntar (0.59.0): el uso del mes trae el motivo.
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/usage")->assertOk()->assertJsonPath('available', false)->assertJsonPath('reason', 'own_key');
    // Sin la clave de la plataforma, el negocio puede poner la suya (0.81.0); apagada, no.
    config(['igr-ai.enabled' => false]);
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/usage")->assertOk()->assertJsonPath('reason', 'disabled');
    config(['igr-ai.enabled' => true]);
    $ai->enabled = true;
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/usage")->assertOk()->assertJsonPath('reason', null);
});

it('resume el perfil con agregados, sin correo ni teléfono, y lo guarda hasta que cambien los datos', function () {
    $contact = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->where('orders_count', '>=', 2)->firstOrFail());
    $facts = app(CurrentWorkspace::class)->run($this->ws, fn () => ProfileSummary::facts($this->ws, $contact));
    $text = $facts['nombre'].' ha hecho '.$facts['pedidos'].' pedidos por '.Money::format($facts['gasto_total'], 'COP').'.';
    $ai = FakeAiGateway::install()->reply($text);

    $url = "{$this->api}/contacts/{$contact->publicId()}/ai-summary";
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('text', $text)->assertJsonPath('source', 'ai');
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('text', $text);
    $prompt = (string) json_encode($ai->requests[0]['request']->messages);
    expect($ai->requests)->toHaveCount(1)->and($prompt)->not->toContain((string) $contact->email)
        ->and($prompt)->not->toContain((string) $contact->last_name)
        ->and($ai->requests[0]['request']->feature)->toBe('profile_summary');

    // Una cifra inventada → plantilla sin IA.
    $contact->forceFill(['orders_count' => $contact->orders_count + 1])->save();
    FakeAiGateway::install()->reply('Gastó $123.456.789.')->reply('Gastó $123.456.789.');
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('source', 'fallback');
});

it('las preguntas rápidas se responden sin IA, con los datos, y quedan en el historial para fijarlas (0.61.0)', function () {
    $ai = FakeAiGateway::install();
    $ai->enabled = false;
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/ai/ask/quick")->assertOk()->json('data');
    expect(collect($list)->pluck('key')->all())->toContain('sales_30d', 'sales_by_channel', 'chat_sales')
        ->and($list[0]['question'])->toBe('¿Cuánto vendí en los últimos 30 días, día por día?');

    $input = QuickQuestions::input($this->ws, 'sales_30d');
    $totals = analystTotals($this, $input);
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/quick", ['key' => 'sales_30d'])->assertCreated();
    expect($res->json('status'))->toBe('answered')
        ->and($res->json('source'))->toBe('fallback')
        ->and($res->json('question'))->toBe('¿Cuánto vendí en los últimos 30 días, día por día?')
        ->and($res->json('result.visual'))->toBe('line')
        ->and($res->json('result.totals.orders'))->toBe($totals['orders'])
        ->and($res->json('result.compare_totals'))->not->toBeNull()
        ->and($res->json('answer'))->toContain(Money::format($totals['revenue'], 'COP'))
        ->and($ai->requests)->toBe([]);
    $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/{$res->json('id')}/save", ['as' => 'dashboard'])->assertOk();
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/saved")->assertOk()->assertJsonCount(1, 'data');

    // Por canal, una barra por canal; una clave que no existe o que no es del negocio no se responde.
    $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/quick", ['key' => 'sales_by_channel'])->assertCreated()->assertJsonPath('result.visual', 'bar');
    $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/quick", ['key' => 'ganancias'])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/quick", ['key' => 'appointments_30d'])->assertUnprocessable();

    // El visor no pregunta.
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->postJson("{$this->api}/ai/ask/quick", ['key' => 'sales_30d'])->assertForbidden();
});

it('las preguntas rápidas solo cuentan los datos de su espacio de trabajo (0.61.0)', function () {
    FakeAiGateway::install()->enabled = false;
    $mine = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/quick", ['key' => 'sales_30d'])->assertCreated()->json('result.totals');
    $expected = analystTotals($this, QuickQuestions::input($this->ws, 'sales_30d'));
    expect($mine['orders'])->toBe($expected['orders'])->and($mine['revenue'])->toEqual($expected['revenue']);
    // Otra persona en otro espacio de trabajo no ve la pregunta ni su respuesta.
    $stranger = $this->userWith2fa();
    $theirs = $this->workspaceFor($stranger, 'Tienda ajena');
    $this->actingAs($stranger)->getJson("/api/w/{$theirs->publicId()}/ai/ask")->assertOk()->assertJsonCount(0, 'data');
    $res = $this->actingAs($stranger)->postJson("/api/w/{$theirs->publicId()}/ai/ask/quick", ['key' => 'sales_30d']);
    expect(in_array($res->status(), [201, 422], true))->toBeTrue();
    if ($res->status() === 201) {
        expect($res->json('result.totals.orders'))->toBe(0);
    }
});

it('la respuesta sin IA dice el periodo en palabras, no en fechas de sistema (0.61.0)', function () {
    expect(CalendarDays::span('2026-12-01', '2026-12-15'))->toBe('del 1 al 15 de diciembre de 2026')
        ->and(CalendarDays::span('2026-11-16', '2026-12-15'))->toBe('del 16 de noviembre al 15 de diciembre de 2026')
        ->and(CalendarDays::span('2025-12-16', '2026-12-15'))->toBe('del 16 de diciembre de 2025 al 15 de diciembre de 2026')
        ->and(CalendarDays::span('2026-12-03', '2026-12-03'))->toBe('del 3 de diciembre de 2026')
        ->and(CalendarDays::span('', 'mañana'))->toBe('del  al mañana');

    FakeAiGateway::install()->enabled = false;
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/quick", ['key' => 'sales_30d'])->assertCreated();
    expect($res->json('answer'))->toStartWith('Esto es lo que encontré del ')->not->toMatch('/\d{4}-\d{2}-\d{2}/');
});

it('una consulta fijada sigue al calendario: «este mes» es el mes de hoy y se ven las fechas (0.78.0)', function () {
    $day = fn (string $d) => CarbonImmutable::parse($d, 'America/Bogota');
    $dates = fn (string $from, string $to, string $q, string $asked, string $today) => implode(' ', SavedPeriod::dates($from, $to, $q, $day($asked), $day($today)));

    expect($dates('2026-12-01', '2026-12-15', '¿Cuánto vendí por los chats este mes?', '2026-12-15', '2027-01-09'))->toBe('2027-01-01 2027-01-09')
        ->and($dates('2026-11-16', '2026-12-15', 'Ventas de los últimos 30 días', '2026-12-15', '2027-01-09'))->toBe('2026-12-11 2027-01-09')
        // El día 30, «este mes» y «los últimos 30 días» tienen las mismas fechas: manda lo que dice la pregunta.
        ->and($dates('2026-11-01', '2026-11-30', 'Ventas de los últimos 30 días', '2026-11-30', '2027-01-09'))->toBe('2026-12-11 2027-01-09')
        ->and($dates('2026-11-01', '2026-11-30', '¿Cuánto vendí el mes pasado?', '2026-12-01', '2027-03-09'))->toBe('2027-02-01 2027-02-28')
        ->and($dates('2026-12-07', '2026-12-13', '¿Cuánto vendí la semana pasada por canal?', '2026-12-15', '2027-01-09'))->toBe('2026-12-28 2027-01-03')
        ->and($dates('2026-12-01', '2026-12-01', '¿Cuánto llevo este mes?', '2026-12-01', '2027-01-09'))->toBe('2027-01-01 2027-01-09')
        ->and($dates('2026-12-14', '2026-12-14', '¿Cuánto vendí ayer?', '2026-12-15', '2027-01-09'))->toBe('2027-01-08 2027-01-08')
        ->and($dates('2026-01-01', '2026-12-15', '¿Cuál fue mi mejor canal?', '2026-12-15', '2027-01-09'))->toBe('2027-01-01 2027-01-09')
        // Lo que nombra una fecha no se mueve.
        ->and($dates('2026-12-01', '2026-12-15', '¿Cuánto vendí en diciembre?', '2026-12-15', '2027-01-09'))->toBe('2026-12-01 2026-12-15')
        ->and($dates('2026-10-05', '2026-10-20', '¿Cómo nos fue en la feria?', '2026-12-15', '2027-01-09'))->toBe('2026-10-05 2026-10-20');

    // Enero del año que viene: los pedidos de ejemplo llegan hasta hoy y no pueden caer ahí, se corra cuando se corra.
    $year = (int) now()->format('Y');
    $next = $year + 1;
    $this->travelTo($day("{$year}-12-15 10:00"));
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask/quick", ['key' => 'sales_by_channel'])->assertCreated()->json('id');
    $this->travelTo($day("{$next}-01-09 10:00"));
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/ask/{$id}/run")->assertOk()
        ->assertJsonPath('result.period', ['from' => "{$next}-01-01", 'to' => "{$next}-01-09", 'label' => "Del 1 al 9 de enero de {$next}"])
        ->assertJsonPath('result.totals.orders', 0);
});

it('si la IA no respondió, lo dice y deja preguntar otra vez en lugar de culpar a la pregunta (0.78.0)', function () {
    FakeAiGateway::install()->failWith('provider');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask", ['question' => '¿Cuánto vendí?'])->assertCreated();
    expect($res->json('status'))->toBe('failed')->and($res->json('retryable'))->toBeTrue()
        ->and($res->json('answer'))->toStartWith('Tu pregunta está bien. La IA no respondió')->not->toContain('No pude responder eso con tus datos');

    // Si lo que no se pudo fue la pregunta, se sigue diciendo eso.
    FakeAiGateway::install()->refuse();
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/ai/ask", ['question' => 'Otra cosa'])->assertCreated();
    expect($res->json('retryable'))->toBeFalse()->and($res->json('answer'))->toContain('No pude responder eso con tus datos');
});
