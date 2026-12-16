<?php

use App\Domain\Intelligence\Jobs\ProcessImportedHistory;
use App\Domain\Segments\Actions\ComputeSegmentsQuietly;
use App\Domain\Segments\Jobs\RecomputeSegmentJob;
use App\Domain\Segments\Library\SegmentLibrary;
use App\Domain\Segments\Models\Segment;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * 0.32.0, K8: los grupos se calculan al instalar la biblioteca y al terminar una importación, sin avisar a las
 * automatizaciones (`emit = false`), en lugar de quedarse en «Calculando…» hasta el recálculo de la noche.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
});

function quietIds(): array
{
    $ids = [];
    Queue::assertPushed(RecomputeSegmentJob::class, function (RecomputeSegmentJob $job) use (&$ids) {
        expect($job->emit)->toBeFalse();
        $ids[] = $job->segmentId;

        return true;
    });

    return $ids;
}

it('calcula sin avisar los grupos que crea la biblioteca, y solo los nuevos', function () {
    config(['igr.segments.compute_after_setup' => true]);
    $ws = $this->ws;
    app(CurrentWorkspace::class)->run($ws, fn () => Segment::query()->where('system_key', 'rfm_champions')->forceDelete());
    Queue::fake([RecomputeSegmentJob::class]);

    expect(app(SegmentLibrary::class)->install($ws))->toBe(1);
    $created = app(CurrentWorkspace::class)->run($ws, fn () => (string) Segment::query()->where('system_key', 'rfm_champions')->value('id'));
    expect(quietIds())->toBe([$created]);

    Queue::fake([RecomputeSegmentJob::class]);
    expect(app(SegmentLibrary::class)->install($ws))->toBe(0);
    Queue::assertNotPushed(RecomputeSegmentJob::class);
});

it('al terminar la historia importada calcula todos los grupos dinámicos del espacio de trabajo, sin los estáticos ni los de otro', function () {
    config(['igr.segments.compute_after_setup' => true]);
    $ws = $this->ws;
    $other = $this->workspaceFor($this->userWith2fa());
    $static = app(CurrentWorkspace::class)->run($ws, fn () => Segment::query()->create(['workspace_id' => $ws->id, 'name' => 'Lista a mano', 'kind' => Segment::KIND_STATIC]));
    $dynamic = app(CurrentWorkspace::class)->run($ws, fn () => Segment::query()->whereNotNull('definition')->where('kind', Segment::KIND_DYNAMIC)->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all());
    Queue::fake([RecomputeSegmentJob::class]);

    ProcessImportedHistory::dispatchSync($ws->id);

    $ids = collect(quietIds())->sort()->values()->all();
    expect($ids)->toBe($dynamic)->and($ids)->not->toContain((string) $static->id);
    $otherIds = DB::table('segments')->where('workspace_id', $other->id)->pluck('id')->map(fn ($id) => (string) $id)->all();
    expect(array_intersect($ids, $otherIds))->toBe([]);
});

it('al terminar una importación de personas calcula los grupos; apagado, no encola nada', function () {
    $csv = "Correo,Nombre\nana@ejemplo.com,Ana\n";
    $mapping = json_encode(['Correo' => 'email', 'Nombre' => 'first_name']);
    $url = "/api/w/{$this->ws->publicId()}/contacts/imports";
    $upload = fn () => UploadedFile::fake()->createWithContent('clientes.csv', $csv);

    Queue::fake([RecomputeSegmentJob::class]);
    $this->actingAs($this->owner)->post($url, ['file' => $upload(), 'mapping' => $mapping], ['Accept' => 'application/json'])->assertStatus(202);
    Queue::assertNotPushed(RecomputeSegmentJob::class);

    config(['igr.segments.compute_after_setup' => true]);
    $this->actingAs($this->owner)->post($url, ['file' => $upload(), 'mapping' => $mapping], ['Accept' => 'application/json'])->assertStatus(202);
    expect(quietIds())->not->toBeEmpty();
    expect(app(ComputeSegmentsQuietly::class)->forSegments($this->ws->id, []))->toBe(0);
});

/*
 * 0.61.0: los grupos se quedaban en «Calculando…» para siempre cuando su primer cálculo nunca corrió (la demo se arma
 * sin nadie que atienda la cola) o se perdió. La lista y el detalle lo retoman, y la demo los calcula al terminar.
 */
it('la lista y el detalle retoman el primer cálculo que nunca corrió, sin tocar los que ya tienen cifras', function () {
    config(['igr.segments.compute_after_setup' => true]);
    $ws = $this->ws;
    [$pending, $done] = app(CurrentWorkspace::class)->run($ws, function () {
        $dynamic = Segment::query()->where('kind', Segment::KIND_DYNAMIC)->whereNotNull('definition')->orderBy('id')->get();
        $pending = $dynamic->first();
        Segment::query()->whereKey($dynamic->skip(1)->pluck('id'))->update(['last_computed_at' => now()]);

        return [$pending, $dynamic->get(1)];
    });
    Queue::fake([RecomputeSegmentJob::class]);

    $this->actingAs($this->owner)->getJson("/api/w/{$ws->publicId()}/segments")->assertOk()
        ->assertJsonPath('data.*.last_computed_at', fn (array $dates) => count(array_filter($dates, fn ($d) => $d === null)) === 1);
    expect(quietIds())->toBe([(string) $pending->id]);

    Queue::fake([RecomputeSegmentJob::class]);
    $this->actingAs($this->owner)->getJson("/api/w/{$ws->publicId()}/segments/{$done->publicId()}")->assertOk();
    Queue::assertNotPushed(RecomputeSegmentJob::class);
    $this->actingAs($this->owner)->getJson("/api/w/{$ws->publicId()}/segments/{$pending->publicId()}")->assertOk();
    expect(quietIds())->toBe([(string) $pending->id]);

    // Apagado (las pruebas de otros módulos): abrir la lista no encola nada.
    config(['igr.segments.compute_after_setup' => false]);
    Queue::fake([RecomputeSegmentJob::class]);
    $this->actingAs($this->owner)->getJson("/api/w/{$ws->publicId()}/segments")->assertOk();
    Queue::assertNotPushed(RecomputeSegmentJob::class);
});

it('la demo calcula todos sus grupos dinámicos aquí mismo, sin cola', function () {
    config(['igr.segments.compute_after_setup' => true]);
    $ws = $this->ws;
    Queue::fake([RecomputeSegmentJob::class]);

    $result = app(ComputeSegmentsQuietly::class)->now($ws);

    Queue::assertNotPushed(RecomputeSegmentJob::class);
    $dynamic = app(CurrentWorkspace::class)->run($ws, fn () => Segment::query()->where('kind', Segment::KIND_DYNAMIC)->whereNotNull('definition')->get());
    expect($result['computed'])->toBe($dynamic->count())->and($result['failed'])->toBe(0)
        ->and($dynamic->every(fn (Segment $s) => $s->last_computed_at !== null))->toBeTrue();

    // Apagado (las demás pruebas de la demo): no calcula nada.
    config(['igr.segments.compute_after_setup' => false]);
    expect(app(ComputeSegmentsQuietly::class)->now($ws))->toBe(['computed' => 0, 'failed' => 0]);
});
