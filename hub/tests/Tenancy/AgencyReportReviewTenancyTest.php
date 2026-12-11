<?php

use App\Domain\Agency\Jobs\SendMonthlyReportJob;
use App\Domain\Agency\Models\MonthlyReportReview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Agency\AgencyWorld;

/*
 * «Revisar antes de enviar» (0.29.0, A5; hub/CLAUDE.md §4): una agencia nunca ve la vista previa, anota ni envía el
 * reporte de un cliente de otra agencia, y «Enviar a todos» solo toca a sus propios clientes.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 08:30:00', 'America/Bogota'));
    Storage::fake('local');
    Queue::fake();
    $this->w = AgencyWorld::make($this);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('otra agencia no ve la vista previa ni anota el reporte de un cliente ajeno', function () {
    $w = $this->w;
    $base = $w->api($w->c, 'agency/reports/'.$w->a->publicId());

    $this->actingAs($w->foreignOwner)->get($base.'/preview?month=2026-11')->assertNotFound();
    $this->actingAs($w->foreignOwner)->putJson($base.'/note', ['month' => '2026-11', 'note' => 'Intruso'])->assertNotFound();
    // Ni entrando por el espacio de trabajo del cliente ajeno.
    $status = $this->actingAs($w->foreignOwner)->putJson($w->api($w->a, 'agency/reports/'.$w->a->publicId().'/note'), ['month' => '2026-11', 'note' => 'Intruso'])->status();
    expect($status)->toBeIn([403, 404]);
    // Y la agencia dueña no anota en el cliente de la otra.
    $this->actingAs($w->member)->putJson($w->api($w->b, 'agency/reports/'.$w->c->publicId().'/note'), ['month' => '2026-11', 'note' => 'Intruso'])->assertNotFound();

    expect(MonthlyReportReview::withoutWorkspaceScope()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'agency.report_note_saved')->count())->toBe(0);
});

it('«Enviar a todos» de una agencia solo encola a sus clientes', function () {
    $w = $this->w;
    $res = $this->actingAs($w->foreignOwner)->postJson($w->api($w->c, 'agency/reports/send-all'), ['month' => '2026-11'])->assertOk();

    expect($res->json('counts.queued'))->toBe(1)
        ->and(collect($res->json('clients'))->pluck('workspace_id')->all())->toBe([$w->c->publicId()])
        ->and(MonthlyReportReview::withoutWorkspaceScope()->pluck('workspace_id')->all())->toBe([$w->c->id]);
    Queue::assertPushed(SendMonthlyReportJob::class, 1);
    Queue::assertPushed(SendMonthlyReportJob::class, fn (SendMonthlyReportJob $j) => $j->workspaceId === $w->c->id);

    // La nota de un cliente no se ve desde otro: cada fila trae solo la suya.
    $this->actingAs($w->member)->putJson($w->api($w->b, 'agency/reports/'.$w->a->publicId().'/note'), ['month' => '2026-11', 'note' => 'Solo de A'])->assertOk();
    $rows = collect($this->actingAs($w->member)->getJson($w->api($w->b, 'agency/reports?month=2026-11'))->json('clients'))->keyBy('workspace_id');
    expect($rows[$w->a->publicId()]['review']['note'])->toBe('Solo de A')
        ->and($rows[$w->b->publicId()]['review']['note'])->toBeNull();
    $foreign = $this->actingAs($w->foreignOwner)->getJson($w->api($w->c, 'agency/reports?month=2026-11'))->assertOk();
    expect(json_encode($foreign->json()))->not->toContain('Solo de A');
});
