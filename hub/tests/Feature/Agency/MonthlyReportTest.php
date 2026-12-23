<?php

use App\Domain\Agency\Console\MonthlyReportsCommand;
use App\Domain\Agency\Mail\MonthlyReportMail;
use App\Domain\Agency\Models\AccountBranding;
use App\Domain\Agency\Models\MonthlyReport;
use App\Domain\Agency\Reports\MonthlyReportFacts;
use App\Domain\Agency\Reports\MonthlyReports;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

function agencyReportData(AgencyWorld $w): void
{
    $nov = CarbonImmutable::parse('2026-11-10 12:00:00', 'America/Bogota');
    // Vende desde septiembre: octubre es un mes entero de historia y sí se compara.
    AgencyWorld::order($w->a, 50000, ['paid_at' => $nov->subMonths(2), 'created_at' => $nov->subMonths(2)]);
    AgencyWorld::order($w->a, 300000, ['attributed_flow_id' => strtoupper((string) Str::ulid()), 'paid_at' => $nov, 'created_at' => $nov]);
    AgencyWorld::order($w->a, 200000, ['paid_at' => $nov, 'created_at' => $nov]);
    AgencyWorld::order($w->a, 100000, ['attributed_flow_id' => strtoupper((string) Str::ulid()), 'paid_at' => $nov->subMonth(), 'created_at' => $nov->subMonth()]);
    DB::table('insights')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $w->a->id, 'detector_key' => 'x', 'severity' => 'warning',
        'title' => 'Clientes en riesgo sin campaña', 'facts' => '{}', 'estimated_impact_ws' => 450000, 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
}

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 08:30:00', 'America/Bogota'));
    Storage::fake('local');
    $this->w = AgencyWorld::make($this);
    agencyReportData($this->w);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('arma los hechos del mes: dinero por módulo, KPI frente al mes anterior, hallazgos y predicciones', function () {
    FakeAiGateway::install()->failWith('provider');
    $report = app(MonthlyReports::class)->generate($this->w->a, MonthlyReports::lastMonth($this->w->a));
    $f = $report->facts;
    $kpis = collect($f['kpis'])->keyBy('clave');

    expect($report->period->format('Y-m'))->toBe('2026-11')
        ->and($f['mes'])->toBe('noviembre de 2026')
        ->and($f['dinero_generado']['total'])->toEqual(300000)
        ->and($f['dinero_generado']['ventas_tienda'])->toEqual(500000)
        ->and($f['dinero_generado']['participacion_pct'])->toEqual(60.0)
        ->and($f['dinero_generado']['mes_anterior'])->toEqual(100000)
        ->and($f['dinero_generado']['cambio_vs_anterior_pct'])->toEqual(200.0)
        ->and($f['dinero_generado']['por_modulo'][0])->toMatchArray(['clave' => 'flows', 'modulo' => 'Automatizaciones', 'pedidos' => 1])
        ->and($kpis['ventas']['valor'])->toEqual(500000)->and($kpis['ventas']['anterior'])->toEqual(100000)->and($kpis['ventas']['cambio_pct'])->toEqual(400.0)
        ->and($kpis['pedidos']['valor'])->toBe(2)
        ->and($kpis->has('leads_nuevos'))->toBeFalse()
        ->and($f['hallazgos'][0]['titulo'])->toBe('Clientes en riesgo sin campaña')
        ->and($f['predicciones'])->toHaveKeys(['clientes_en_riesgo_alto', 'valor_futuro_12m', 'compras_esperadas_30_dias'])
        ->and(json_encode($f))->not->toContain('@');
});

it('R18: contra un mes en el que el negocio casi no existía van las cifras, sin un «+400 %» que no dice nada', function () {
    FakeAiGateway::install()->failWith('provider');
    // Su primera venta fue el 10 de octubre: octubre no fue un mes entero.
    DB::table('orders')->where('workspace_id', $this->w->a->id)->where('paid_at', '<', '2026-10-01')->delete();
    $report = app(MonthlyReports::class)->generate($this->w->a, MonthlyReports::lastMonth($this->w->a));
    $money = $report->facts['dinero_generado'];
    $sales = collect($report->facts['kpis'])->firstWhere('clave', 'ventas');

    expect($money['mes_anterior'])->toEqual(100000)->and($money['cambio_vs_anterior_pct'])->toBeNull()
        ->and($sales['anterior'])->toEqual(100000)->and($sales['cambio_pct'])->toBeNull()
        ->and((string) $report->summary)->not->toContain('200')->not->toContain('más que');
});

it('E18: sin predicciones el PDF no muestra «Valor futuro $0»: dice «—» con el motivo', function () {
    FakeAiGateway::install()->failWith('provider');
    $report = app(MonthlyReports::class)->generate($this->w->a, MonthlyReports::lastMonth($this->w->a));
    $render = fn (MonthlyReport $r) => view('agency.monthly-report-pdf', ['report' => $r, 'facts' => (array) $r->facts,
        'brand' => app(Branding::class)->for($this->w->a), 'logo' => null, 'barColor' => '#4F46E5'])->render();

    expect($report->facts['predicciones']['valor_futuro_12m'])->toBeNull();
    $html = $render($report);
    expect($html)->toContain('Valor futuro de los clientes (12 meses)')->toContain('Todavía no hay predicciones')->not->toContain('$0');

    // Con predicciones, la cifra.
    DB::table('contacts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->w->a->id, 'predicted_clv_12m_ws' => 750000, 'created_at' => now(), 'updated_at' => now()]);
    $report = app(MonthlyReports::class)->generate($this->w->a, MonthlyReports::lastMonth($this->w->a), force: true);
    expect($report->facts['predicciones']['valor_futuro_12m'])->toEqual(750000)
        ->and($render($report))->toContain('$750.000')->not->toContain('Todavía no hay predicciones');

    // Un contacto borrado no suma en lo que se espera del negocio (0.84.0).
    DB::table('contacts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->w->a->id, 'predicted_clv_12m_ws' => 900000, 'churn_band' => 'high',
        'expected_next_order_at' => now()->addDays(5), 'deleted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $report = app(MonthlyReports::class)->generate($this->w->a, MonthlyReports::lastMonth($this->w->a), force: true);
    expect($report->facts['predicciones'])->toEqual(['clientes_en_riesgo_alto' => 0, 'valor_futuro_12m' => 750000, 'compras_esperadas_30_dias' => 0]);
});

it('en un sitio corporativo sin tienda el reporte habla de negocios cerrados con los leads ganados', function () {
    FakeAiGateway::install()->failWith('provider');
    $ws = $this->w->b;
    DB::table('orders')->where('workspace_id', $ws->id)->delete();
    $nov = CarbonImmutable::parse('2026-11-12 10:00:00', 'America/Bogota');
    foreach ([['form', '3500000', 'won'], ['booking', '1500000', 'won'], ['quote', null, 'new']] as [$origin, $value, $stage]) {
        DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'contact_id' => strtoupper((string) Str::ulid()),
            'stage' => $stage, 'origin' => $origin, 'value_ws' => $value, 'won_at' => $stage === 'won' ? $nov : null, 'created_at' => $nov, 'updated_at' => $nov]);
    }
    $report = app(MonthlyReports::class)->generate($ws, MonthlyReports::lastMonth($ws));
    $f = $report->facts;
    $kpis = collect($f['kpis'])->keyBy('clave');

    expect($f['modo'])->toBe('servicios')
        ->and($f['dinero_generado']['total'])->toEqual(5000000)
        ->and($kpis->keys()->all())->toBe(['ventas', 'leads_nuevos', 'leads_ganados', 'ticket_promedio'])
        ->and($kpis['ventas']['valor'])->toEqual(5000000)->and($kpis['leads_ganados']['valor'])->toBe(2)->and($kpis['leads_nuevos']['valor'])->toBe(3)
        ->and($report->summary)->toContain('2 negocios cerrados')->not->toContain('pedidos');
});

it('el resumen con IA solo pasa si cada cifra está en los hechos; si no, va la plantilla', function () {
    $ai = FakeAiGateway::install()->replyJson([
        'resumen' => 'En noviembre de 2026 la plataforma generó $300.000, el 60 % de tus ventas, 200 % más que en octubre.',
        'destacados' => ['Los flujos automáticos aportaron $300.000.'],
        'siguiente_paso' => 'Lanza una campaña para los clientes en riesgo.',
    ]);
    $report = app(MonthlyReports::class)->generate($this->w->a, MonthlyReports::lastMonth($this->w->a));
    expect($report->summary_source)->toBe('ai')
        ->and($report->summary)->toContain('$300.000')->toContain('Para el próximo mes')
        ->and($ai->requests[0]['request']->feature)->toBe('monthly_report');

    FakeAiGateway::install()
        ->replyJson(['resumen' => 'Generaste $9.999.999 este mes.', 'destacados' => [], 'siguiente_paso' => 'Sigue así.'])
        ->replyJson(['resumen' => 'Fueron 77 pedidos.', 'destacados' => [], 'siguiente_paso' => 'Sigue así.']);
    $again = app(MonthlyReports::class)->generate($this->w->a, MonthlyReports::lastMonth($this->w->a), force: true);
    expect($again->summary_source)->toBe('fallback')
        ->and($again->summary)->toContain('$300.000')->toContain('60,0 %')->toContain('200,0 % más')
        ->and($again->summary)->not->toContain('9.999.999')
        ->and(MonthlyReport::withoutWorkspaceScope()->count())->toBe(1);
});

it('genera el PDF con la marca de la agencia y lo envía a los dueños con el remitente verificado', function () {
    Mail::fake();
    FakeAiGateway::install()->failWith('provider');
    AccountBranding::query()->create(['account_id' => $this->w->agency->id, 'brand_name' => 'Imagina La Web', 'primary_color' => '#0F766E',
        'sender_name' => 'Reportes Imagina', 'sender_email' => 'reportes@imaginalaweb.co', 'support_email' => 'soporte@imaginalaweb.co', 'white_label' => true]);
    DB::table('channel_accounts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->w->a->id, 'channel' => 'email', 'provider' => 'ses',
        'display_name' => 'Correo', 'identity' => 'imaginalaweb.co', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $viewer = $this->addMember($this->w->a, WorkspaceRole::Viewer);

    $reports = app(MonthlyReports::class);
    $report = $reports->generate($this->w->a, MonthlyReports::lastMonth($this->w->a));
    $pdf = Storage::disk('local')->get((string) $report->pdf_path);
    expect($report->pdf_path)->toBe('agency/reports/'.$this->w->a->id.'/2026-11.pdf')
        ->and(substr((string) $pdf, 0, 4))->toBe('%PDF');

    $result = $reports->send($this->w->a, $report->refresh());
    expect($result)->toBe(['status' => 'sent', 'count' => 1]);
    Mail::assertQueued(MonthlyReportMail::class, fn (MonthlyReportMail $m) => $m->hasTo($this->w->clientOwnerA->email));
    Mail::assertQueued(MonthlyReportMail::class, 1); // solo los dueños: ni el viewer ni la agencia

    $mail = new MonthlyReportMail($this->w->a->id, $report->id, 'Carla Cliente');
    $envelope = $mail->envelope();
    expect($envelope->from->address)->toBe('reportes@imaginalaweb.co')
        ->and($envelope->subject)->toContain('$300.000')
        ->and($mail->attachments())->toHaveCount(1)
        ->and($mail->render())->toContain('Imagina La Web')->not->toContain('con Imagina Growth');

    $report->refresh();
    expect($report->sent_at)->not->toBeNull()
        ->and($report->recipients['count'])->toBe(1)
        ->and($report->recipients['masked'][0])->not->toBe($this->w->clientOwnerA->email)
        ->and(json_encode($report->recipients))->not->toContain($this->w->clientOwnerA->email)
        ->and($reports->send($this->w->a, $report)['status'])->toBe('already_sent');
    expect(DB::table('audit_logs')->where('action', 'agency.report_sent')->count())->toBe(1);
});

it('sin dominio verificado el correo sale con el remitente de la plataforma', function () {
    FakeAiGateway::install()->failWith('provider');
    AccountBranding::query()->create(['account_id' => $this->w->agency->id, 'brand_name' => 'Imagina La Web', 'sender_email' => 'reportes@imaginalaweb.co']);
    $report = app(MonthlyReports::class)->generate($this->w->a, MonthlyReports::lastMonth($this->w->a));
    $envelope = (new MonthlyReportMail($this->w->a->id, $report->id, 'Carla'))->envelope();
    expect($envelope->from->address)->not->toBe('reportes@imaginalaweb.co');
});

it('el comando genera y envía desde el día 1 a las 08:00 locales y hasta el día 3, una sola vez', function () {
    Mail::fake();
    FakeAiGateway::install()->failWith('provider');
    $at = fn (string $when) => MonthlyReportsCommand::isDue('America/Bogota', CarbonImmutable::parse($when, 'America/Bogota'));
    expect(MonthlyReportsCommand::isDue('America/Bogota'))->toBeTrue()
        ->and(MonthlyReportsCommand::isDue('America/Mexico_City'))->toBeFalse()   // allá son las 07:30
        ->and($at('2026-12-01 21:17'))->toBeTrue()
        ->and($at('2026-12-02 07:17'))->toBeFalse()
        ->and($at('2026-12-03 23:17'))->toBeTrue()
        ->and($at('2026-12-04 08:17'))->toBeFalse();
    // El negocio que se creó después del mes no recibe un reporte vacío.
    DB::table('workspaces')->update(['created_at' => CarbonImmutable::parse('2026-10-01 12:00', 'America/Bogota')]);

    $this->artisan('igr:agency:monthly-reports', ['--due' => true, '--sync' => true])->assertSuccessful();
    $this->artisan('igr:agency:monthly-reports', ['--due' => true, '--sync' => true])->assertSuccessful();
    expect(MonthlyReport::withoutWorkspaceScope()->where('workspace_id', $this->w->a->id)->count())->toBe(1);
    Mail::assertQueued(MonthlyReportMail::class, fn (MonthlyReportMail $m) => $m->hasTo($this->w->clientOwnerA->email));
    Mail::assertQueuedCount(3); // un dueño por cliente (A, B y C), una vez
});

it('si el servidor estuvo caído el día 1, el reporte sale el día 2 y no se repite', function () {
    Mail::fake();
    FakeAiGateway::install()->failWith('provider');
    DB::table('workspaces')->update(['created_at' => CarbonImmutable::parse('2026-10-01 12:00', 'America/Bogota')]);
    DB::table('workspaces')->where('id', $this->w->c->id)->update(['created_at' => now()]);   // se creó en diciembre
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 15:17:00', 'America/Bogota'));
    $this->artisan('igr:agency:monthly-reports', ['--due' => true, '--sync' => true])->assertSuccessful();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 09:17:00', 'America/Bogota'));
    $this->artisan('igr:agency:monthly-reports', ['--due' => true, '--sync' => true])->assertSuccessful();

    Mail::assertQueuedCount(2); // A y B, una vez cada uno
    expect(MonthlyReport::withoutWorkspaceScope()->where('workspace_id', $this->w->c->id)->exists())->toBeFalse();
});

it('decide si es tienda o servicios con la misma regla que el informe semanal', function () {
    // Una clínica con WooCommerce para vender cepillos: se declaró de servicios y los dos informes hablan de negocios cerrados.
    $this->w->a->forceFill(['vertical' => 'health'])->save();
    expect(MonthlyReportFacts::mode($this->w->a))->toBe('servicios')
        ->and(app(CurrentWorkspace::class)->run($this->w->a, fn () => StrategyContext::for($this->w->a)->businessType()))->toBe('services');
    $this->w->a->forceFill(['vertical' => 'store'])->save();
    expect(MonthlyReportFacts::mode($this->w->a))->toBe('tienda');
});

it('el cliente ve y descarga sus reportes; generar y reenviar es del dueño o de la agencia', function () {
    Mail::fake();
    FakeAiGateway::install()->failWith('provider');
    $w = $this->w;
    $viewer = $this->addMember($w->a, WorkspaceRole::Viewer);

    $this->actingAs($viewer)->postJson($w->api($w->a, 'reports/generate'), ['month' => '2026-11'])->assertForbidden();
    $gen = $this->actingAs($w->clientOwnerA)->postJson($w->api($w->a, 'reports/generate'), ['month' => '2026-11', 'send' => true])->assertCreated();
    $id = $gen->json('report.id');
    expect($gen->json('report.generated'))->toEqual(300000)->and($gen->json('sent.status'))->toBe('sent');

    $this->actingAs($viewer)->getJson($w->api($w->a, 'reports'))->assertOk()->assertJsonPath('reports.0.id', $id)->assertJsonPath('can_manage', false);
    $pdf = $this->actingAs($viewer)->get($w->api($w->a, "reports/{$id}/pdf"))->assertOk();
    expect($pdf->headers->get('content-type'))->toBe('application/pdf');
    $this->actingAs($viewer)->postJson($w->api($w->a, "reports/{$id}/send"))->assertForbidden();

    // La agencia: todos sus clientes del mes; no los de otra agencia.
    $agency = $this->actingAs($w->member)->getJson($w->api($w->b, 'agency/reports?month=2026-11'))->assertOk();
    $rows = collect($agency->json('clients'))->keyBy('workspace_id');
    expect($rows)->toHaveCount(2)->and($rows[$w->a->publicId()]['report']['id'])->toBe($id)->and($rows[$w->b->publicId()]['report'])->toBeNull();
    $this->actingAs($w->member)->get($w->api($w->b, 'agency/reports/'.$w->a->publicId()."/{$id}/pdf"))->assertOk();
    $this->actingAs($w->member)->postJson($w->api($w->b, 'agency/reports/'.$w->a->publicId()."/{$id}/send"))->assertOk()->assertJsonPath('sent.status', 'sent');
    $this->actingAs($w->member)->get($w->api($w->b, 'agency/reports/'.$w->b->publicId()."/{$id}/pdf"))->assertNotFound(); // el reporte es de otro cliente
    $this->actingAs($w->foreignOwner)->get($w->api($w->c, 'agency/reports/'.$w->a->publicId()."/{$id}/pdf"))->assertNotFound();
});
