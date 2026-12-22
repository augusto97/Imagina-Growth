<?php

use App\Domain\Agency\Jobs\SendMonthlyReportJob;
use App\Domain\Agency\Mail\MonthlyReportMail;
use App\Domain\Agency\Models\MonthlyReport;
use App\Domain\Agency\Models\MonthlyReportReview;
use App\Domain\Agency\Reports\MonthlyReportFacts;
use App\Domain\Agency\Reports\MonthlyReportReviews;
use App\Domain\Agency\Reports\MonthlyReports;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Billing\Queries\PlatformReturn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Contracts\Branding;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

/*
 * «Revisar antes de enviar» del reporte mensual (0.29.0, A5): retorno frente al plan, vista previa del PDF, nota de la
 * agencia y «Enviar a todos» (uno por cliente y mes, con su estado).
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 08:30:00', 'America/Bogota'));
    Storage::fake('local');
    Mail::fake();
    FakeAiGateway::install()->failWith('provider');
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->w = AgencyWorld::make($this);
    $nov = CarbonImmutable::parse('2026-11-10 12:00:00', 'America/Bogota');
    AgencyWorld::order($this->w->a, 300000, ['attributed_flow_id' => strtoupper((string) Str::ulid()), 'paid_at' => $nov, 'created_at' => $nov]);
    AgencyWorld::order($this->w->a, 200000, ['paid_at' => $nov, 'created_at' => $nov]);
    AgencyWorld::order($this->w->a, 100000, ['attributed_flow_id' => strtoupper((string) Str::ulid()), 'paid_at' => $nov->subMonth(), 'created_at' => $nov->subMonth()]);
    // La agencia (Colombia) paga «Tienda · Inicio» por cliente: $199.000 al mes.
    DB::table('accounts')->where('id', $this->w->agency->id)->update(['plan_id' => 'tienda_inicio']);
    app(PlanResolver::class)->refresh($this->w->a);
    app(PlanResolver::class)->refresh($this->w->b);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('el reporte dice cuántas veces devolvió la plataforma lo que cuesta, con el mes anterior, en la misma cifra que Plan y facturación', function () {
    $report = app(MonthlyReports::class)->generate($this->w->a, MonthlyReports::lastMonth($this->w->a));
    $r = $report->facts['retorno'];

    expect($r)->toMatchArray(['generado' => 300000.0, 'precio_plan' => 199000.0, 'plan' => 'Tienda · Inicio', 'veces' => 1.5, 'sin_precio' => null])
        ->and($r['mes_anterior'])->toEqual(['generado' => 100000, 'veces' => 0.5])
        ->and($report->summary)->toContain('1,5 veces lo que cuesta el plan ($199.000)');

    // La misma cuenta que «Plan y facturación» (PlatformReturn), con el mismo dinero de MoneyGenerated.
    $billing = app(PlatformReturn::class)->forMonth($this->w->a, MonthlyReports::lastMonth($this->w->a));
    expect($billing['current']['generated'])->toEqual($r['generado'])
        ->and($billing['price'])->toEqual($r['precio_plan'])
        ->and($billing['current']['ratio'])->toEqual($r['veces'])
        ->and($billing['previous']['ratio'])->toEqual($r['mes_anterior']['veces'])
        ->and($billing['in_progress'])->toBeFalse()
        ->and($billing['change_pct'])->toEqual(200.0)
        ->and($billing['current']['sources'][0])->toMatchArray(['key' => 'flows', 'revenue' => 300000.0, 'orders' => 1]);

    $html = view('agency.monthly-report-pdf', ['report' => $report, 'facts' => (array) $report->facts,
        'brand' => app(Branding::class)->for($this->w->a), 'logo' => null, 'barColor' => '#4F46E5'])->render();
    expect($html)->toContain('Lo que te devolvió la plataforma')->toContain('1,5 veces lo que pagas')->toContain('$199.000');
});

it('con el plan gratuito el reporte muestra lo generado, sin veces', function () {
    DB::table('accounts')->where('id', $this->w->agency->id)->update(['plan_id' => 'diagnostico']);
    app(PlanResolver::class)->refresh($this->w->a);

    $facts = app(MonthlyReportFacts::class)->build($this->w->a, MonthlyReports::lastMonth($this->w->a));
    expect($facts['retorno'])->toMatchArray(['generado' => 300000.0, 'precio_plan' => null, 'veces' => null, 'sin_precio' => 'free']);

    // Sin dinero generado y sin precio, el bloque no sale.
    $b = app(MonthlyReportFacts::class)->build($this->w->b, MonthlyReports::lastMonth($this->w->b));
    expect($b)->not->toHaveKey('retorno');
});

it('la nota de la agencia se guarda cifrada, va en el PDF y se edita hasta que el reporte sale', function () {
    $w = $this->w;
    $url = $w->api($w->b, 'agency/reports/'.$w->a->publicId().'/note');
    $note = 'Este mes lanzamos la campaña de Navidad. Seguimos con la del Día de la Madre.';

    $res = $this->actingAs($w->member)->putJson($url, ['month' => '2026-11', 'note' => $note])->assertOk();
    expect($res->json('client.review'))->toMatchArray(['status' => 'pending', 'note' => $note, 'editable' => true]);

    $raw = DB::table('monthly_report_reviews')->where('workspace_id', $w->a->id)->value('note');
    expect($raw)->not->toBeNull()->not->toContain('Navidad');
    $audit = DB::table('audit_logs')->where('action', 'agency.report_note_saved')->first();
    expect($audit)->not->toBeNull()->and((string) $audit->changes)->not->toContain('Navidad')->toContain('"chars"');

    // La vista previa: el PDF con la nota, sin guardar el reporte.
    $seen = [];
    View::composer('agency.monthly-report-pdf', function ($view) use (&$seen) {
        $seen[] = $view->getData()['note'] ?? null;
    });
    $pdf = $this->actingAs($w->member)->get($w->api($w->b, 'agency/reports/'.$w->a->publicId().'/preview?month=2026-11'))->assertOk();
    expect(substr((string) $pdf->getContent(), 0, 4))->toBe('%PDF')
        ->and($pdf->headers->get('content-type'))->toBe('application/pdf')
        ->and($pdf->headers->get('cache-control'))->toContain('no-store')
        ->and($seen)->toBe([$note])
        ->and(MonthlyReport::withoutWorkspaceScope()->count())->toBe(0);

    // Generado: el PDF guardado también la lleva; al cambiarla se vuelve a armar.
    $report = app(MonthlyReports::class)->generate($w->a, MonthlyReports::lastMonth($w->a));
    $this->actingAs($w->owner)->putJson($url, ['month' => '2026-11', 'note' => 'Otra nota'])->assertOk()
        ->assertJsonPath('client.review.status', 'ready')->assertJsonPath('client.review.note', 'Otra nota');
    expect(end($seen))->toBe('Otra nota');

    // Enviado: ya no se cambia.
    app(MonthlyReports::class)->send($w->a, $report->refresh());
    $this->actingAs($w->member)->putJson($url, ['month' => '2026-11', 'note' => 'Tarde'])->assertStatus(409);
    expect(MonthlyReportReviews::review($w->a, MonthlyReports::lastMonth($w->a))?->note)->toBe('Otra nota');

    // Vacía la borra; demasiado larga, 422.
    $this->actingAs($w->member)->putJson($w->api($w->b, 'agency/reports/'.$w->b->publicId().'/note'), ['month' => '2026-11', 'note' => str_repeat('a', MonthlyReportReview::NOTE_MAX + 1)])
        ->assertUnprocessable();
    $this->actingAs($w->member)->putJson($w->api($w->b, 'agency/reports/'.$w->b->publicId().'/note'), ['month' => '2026-11', 'note' => '  '])
        ->assertOk()->assertJsonPath('client.review.note', null);
});

it('«Enviar a todos» encola uno por cliente y mes, no repite y muestra en qué va cada uno', function () {
    Queue::fake();
    $w = $this->w;
    $url = $w->api($w->b, 'agency/reports/send-all');

    $first = $this->actingAs($w->member)->postJson($url, ['month' => '2026-11'])->assertOk();
    expect($first->json('counts'))->toBe(['queued' => 2, 'already_sent' => 0, 'already_queued' => 0, 'draft' => 0])
        ->and(collect($first->json('clients'))->pluck('review.status')->unique()->all())->toBe(['queued']);
    Queue::assertPushed(SendMonthlyReportJob::class, 2);
    Queue::assertPushed(SendMonthlyReportJob::class, fn (SendMonthlyReportJob $j) => $j->workspaceId === $w->a->id && $j->month === '2026-11');
    expect(DB::table('audit_logs')->where('action', 'agency.report_queued')->count())->toBe(2);

    // Otra vez: no vuelve a encolar.
    $again = $this->actingAs($w->owner)->postJson($url, ['month' => '2026-11'])->assertOk();
    expect($again->json('counts'))->toBe(['queued' => 0, 'already_sent' => 0, 'already_queued' => 2, 'draft' => 0]);
    Queue::assertPushed(SendMonthlyReportJob::class, 2);

    // El trabajo de A sale; el de B falla (sin dueños que reciban).
    app()->call([new SendMonthlyReportJob($w->a->id, '2026-11'), 'handle']);
    MonthlyReportReviews::finished($w->b->id, '2026-11', 'no_recipients');
    (new UniqueLock(app(Cache::class)))->release(new SendMonthlyReportJob($w->b->id, '2026-11')); // lo suelta el worker al terminar
    $rows = collect($this->actingAs($w->member)->getJson($w->api($w->b, 'agency/reports?month=2026-11'))->assertOk()->json('clients'))->keyBy('workspace_id');
    expect($rows[$w->a->publicId()]['review'])->toMatchArray(['status' => 'sent', 'editable' => false])
        ->and($rows[$w->b->publicId()]['review'])->toMatchArray(['status' => 'failed', 'error' => 'no_recipients']);
    Mail::assertQueued(MonthlyReportMail::class, 1);

    // El enviado no se reenvía; el que falló se vuelve a encolar.
    $third = $this->actingAs($w->member)->postJson($url, ['month' => '2026-11'])->assertOk();
    expect($third->json('counts'))->toBe(['queued' => 1, 'already_sent' => 1, 'already_queued' => 0, 'draft' => 0]);
    Queue::assertPushed(SendMonthlyReportJob::class, 3);

    // Un trabajo que se perdió (más de 30 minutos en cola) se puede volver a encolar.
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(MonthlyReportReviews::QUEUED_MINUTES + 1));
    expect($this->actingAs($w->member)->postJson($url, ['month' => '2026-11'])->json('counts.queued'))->toBe(1);

    // El trabajo que falla del todo deja el error.
    (new SendMonthlyReportJob($w->b->id, '2026-11'))->failed(new RuntimeException('x'));
    expect(MonthlyReportReviews::state($w->b, null, MonthlyReportReviews::review($w->b, MonthlyReports::lastMonth($w->b))))
        ->toMatchArray(['status' => 'failed', 'error' => 'error']);
});

it('un mes sin terminar es un borrador: no sale en lote ni solo, y a mano solo si se confirma', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 10:00:00', 'America/Bogota'));
    $w = $this->w;
    $dec = CarbonImmutable::parse('2026-12-05 12:00:00', 'America/Bogota');
    AgencyWorld::order($w->a, 400000, ['attributed_flow_id' => strtoupper((string) Str::ulid()), 'paid_at' => $dec, 'created_at' => $dec]);
    // Un pedido del 25 de noviembre: no entra en «los mismos días del mes anterior».
    $late = CarbonImmutable::parse('2026-11-25 12:00:00', 'America/Bogota');
    AgencyWorld::order($w->a, 900000, ['attributed_flow_id' => strtoupper((string) Str::ulid()), 'paid_at' => $late, 'created_at' => $late]);
    $base = 'agency/reports/'.$w->a->publicId();

    $gen = $this->actingAs($w->member)->postJson($w->api($w->b, "{$base}/generate"), ['month' => '2026-12'])->assertCreated();
    expect($gen->json('report'))->toMatchArray(['data_until' => '2026-12-20', 'in_progress' => true, 'generated' => 400000.0, 'summary_source' => 'fallback'])
        ->and($gen->json('report.facts.dinero_generado.mes_anterior'))->toEqual(300000)   // del 1 al 20 de noviembre
        ->and($gen->json('report.summary'))->toContain('mismos días del mes anterior');
    $id = $gen->json('report.id');
    $row = fn (string $month) => collect($this->actingAs($w->member)->getJson($w->api($w->b, "agency/reports?month={$month}"))->assertOk()->json('clients'))->firstWhere('workspace_id', $w->a->publicId());
    expect($row('2026-12'))->toMatchArray(['in_progress' => true])->and($row('2026-12')['review'])->toMatchArray(['status' => 'draft', 'editable' => true])
        ->and($row('2026-11'))->toMatchArray(['in_progress' => false]);

    // Ni en lote, ni con el trabajo, ni a mano sin decir que es un borrador.
    expect($this->actingAs($w->member)->postJson($w->api($w->b, 'agency/reports/send-all'), ['month' => '2026-12'])->assertOk()->json('counts'))
        ->toBe(['queued' => 0, 'already_sent' => 0, 'already_queued' => 0, 'draft' => 2]);
    dispatch_sync(new SendMonthlyReportJob($w->a->id, '2026-12', true));
    $this->actingAs($w->member)->postJson($w->api($w->b, "{$base}/{$id}/send"))->assertUnprocessable();
    $this->actingAs($w->member)->postJson($w->api($w->b, "{$base}/generate"), ['month' => '2026-12', 'send' => true])->assertUnprocessable();
    $this->actingAs($w->clientOwnerA)->postJson($w->api($w->a, "reports/{$id}/send"))->assertUnprocessable();
    Mail::assertNothingQueued();

    // Confirmado, sale diciendo que es un avance, con los datos de hoy; el cliente no lo cuenta como el del mes.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 10:00:00', 'America/Bogota'));
    $this->actingAs($w->member)->postJson($w->api($w->b, "{$base}/{$id}/send"), ['draft' => true])->assertOk()
        ->assertJsonPath('sent.status', 'sent')->assertJsonPath('report.data_until', '2026-12-21');
    Mail::assertQueued(MonthlyReportMail::class, 1);
    $report = MonthlyReport::withoutWorkspaceScope()->where('workspace_id', $w->a->id)->whereDate('period', '2026-12-01')->firstOrFail();
    $mail = new MonthlyReportMail($w->a->id, $report->id, 'Carla');
    expect($mail->envelope()->subject)->toContain('Avance de diciembre de 2026')->and($mail->render())->toContain('datos hasta el 21 de diciembre');
    $html = view('agency.monthly-report-pdf', ['report' => $report, 'facts' => (array) $report->facts, 'brand' => app(Branding::class)->for($w->a), 'logo' => null, 'barColor' => '#4F46E5'])->render();
    expect($html)->toContain('Borrador')->toContain('Datos hasta el 21 de diciembre')->toContain('Mismos días del mes anterior');
    expect($row('2026-12')['review'])->toMatchArray(['status' => 'draft', 'editable' => true]);

    // Un mes que no ha empezado no se genera.
    $this->actingAs($w->member)->postJson($w->api($w->b, "{$base}/generate"), ['month' => '2027-01'])->assertUnprocessable();
});

it('terminado el mes, el envío automático rehace el que se armó a medias aunque se haya mandado', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 10:00:00', 'America/Bogota'));
    $w = $this->w;
    $report = app(MonthlyReports::class)->generate($w->a, CarbonImmutable::now('America/Bogota'));
    expect(app(MonthlyReports::class)->send($w->a, $report)['status'])->toBe('draft')
        ->and(app(MonthlyReports::class)->send($w->a, $report, confirmedDraft: true)['status'])->toBe('sent');
    // El de B es de antes de la 0.76.0: sin el día de corte en sus hechos.
    $old = app(MonthlyReports::class)->generate($w->b, CarbonImmutable::now('America/Bogota'));
    $facts = $old->facts;
    unset($facts['periodo']['datos_hasta']);
    $old->forceFill(['facts' => $facts, 'sent_at' => now()])->save();
    foreach ([$w->a, $w->b] as $ws) {
        $end = CarbonImmutable::parse('2026-12-28 12:00:00', 'America/Bogota');
        AgencyWorld::order($ws, 700000, ['attributed_flow_id' => strtoupper((string) Str::ulid()), 'paid_at' => $end, 'created_at' => $end]);
    }

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-01 08:17:00', 'America/Bogota'));
    expect(MonthlyReportReviews::state($w->a, $report->refresh(), null))->toMatchArray(['status' => 'draft', 'editable' => true]);
    $this->artisan('igr:agency:monthly-reports', ['--due' => true, '--sync' => true])->assertSuccessful();

    foreach ([$w->a, $w->b] as $ws) {
        $done = MonthlyReport::withoutWorkspaceScope()->where('workspace_id', $ws->id)->whereDate('period', '2026-12-01')->firstOrFail();
        expect($done->facts['periodo']['datos_hasta'])->toBeNull()
            ->and($done->facts['dinero_generado']['total'])->toEqual(700000)
            ->and($done->facts['dinero_generado']['mes_anterior'])->toEqual($ws->is($w->a) ? 300000 : 0)
            ->and($done->sent_at?->toDateString())->toBe('2027-01-01')
            ->and(MonthlyReportReviews::state($ws, $done, null)['status'])->toBe('sent');
    }
    Mail::assertQueued(MonthlyReportMail::class, 4); // el avance de A y el completo de A, B y el de la otra agencia
});

it('solo las personas de la agencia revisan, anotan y envían', function () {
    $w = $this->w;
    $this->actingAs($w->clientOwnerA)->get($w->api($w->a, 'agency/reports/'.$w->a->publicId().'/preview?month=2026-11'))->assertForbidden();
    $this->actingAs($w->clientOwnerA)->putJson($w->api($w->a, 'agency/reports/'.$w->a->publicId().'/note'), ['month' => '2026-11', 'note' => 'x'])->assertForbidden();
    $this->actingAs($w->clientOwnerA)->postJson($w->api($w->a, 'agency/reports/send-all'), ['month' => '2026-11'])->assertForbidden();
    $this->actingAs($w->member)->postJson($w->api($w->b, 'agency/reports/send-all'), [])->assertUnprocessable();
    expect(MonthlyReportReview::withoutWorkspaceScope()->count())->toBe(0);
});
