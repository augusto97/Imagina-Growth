<?php

use App\Domain\Agency\Portable\PortableExporter;
use App\Domain\Agency\Portable\PortableImporter;
use App\Domain\Agency\Rollout\PieceParts;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Models\Template;
use Tests\Feature\Agency\AgencyWorld;
use Tests\Feature\Agency\RolloutPieces;

/*
 * 0.94.0, docs/diseno/para-la-agencia.md §2: la huella de una pieza sale de volver a exportar lo que quedó en el cliente. Lo que el importador
 * ajusta al llegar y lo que cambia solo no parecen un cambio del cliente.
 */

function agrPrint($ws, string $kind, string $id): string
{
    return PieceParts::print(PieceParts::hashes(app(PortableExporter::class)->trace($ws, $kind, $id, draft: true)['bundle']));
}

beforeEach(function () {
    $this->w = AgencyWorld::make($this);
    $this->connectedSite($this->w->a, 'pinturasla14.test');
    $this->connectedSite($this->w->b, 'cafesierra.test');
});

it('exportar, importar y volver a exportar da la misma huella', function (string $kind) {
    $w = $this->w;
    $id = RolloutPieces::all($w->a, $w->clientOwnerA)[$kind];
    $bundle = app(PortableExporter::class)->export($w->a, $kind, $id);
    $copy = app(PortableImporter::class)->import($w->b, $bundle, $w->member, 'Con otro nombre');

    expect(PieceParts::of($bundle))->not->toBeEmpty()
        ->and(PieceParts::of(app(PortableExporter::class)->trace($w->b, $kind, $copy['id'], draft: true)['bundle']))->toBe(PieceParts::of($bundle))
        ->and(agrPrint($w->b, $kind, $copy['id']))->toBe(agrPrint($w->a, $kind, $id));
})->with(['flow', 'segment', 'widget', 'template', 'campaign', 'agent']);

it('lo que cambia solo no cuenta: publicar, mover un paso, renombrar o tocar sin cambiar nada', function () {
    $w = $this->w;
    $flow = RolloutPieces::flow($w->a, $w->clientOwnerA);
    $before = agrPrint($w->a, 'flow', $flow->publicId());
    RolloutPieces::in($w->a, function () use ($flow, $w): void {
        $draft = $flow->draftVersion();
        $graph = $draft->graph;
        $graph['nodes'][1]['position'] = ['x' => 900, 'y' => 900];
        $graph['nodes'] = array_reverse($graph['nodes']);
        $draft->forceFill(['graph' => $graph])->save();
        app(PublishFlow::class)->handle($flow->refresh(), $w->clientOwnerA->id);
        $flow->refresh()->forceFill(['name' => 'El de siempre', 'status' => Flow::ACTIVE])->save();
        Template::query()->where('name', 'Gracias')->firstOrFail()->forceFill(['name' => 'Gracias (viejo)', 'updated_at' => now()->addDay()])->save();
    });
    expect(agrPrint($w->a, 'flow', $flow->publicId()))->toBe($before);
});

it('un cambio de verdad sí cuenta, y se sabe cuál', function () {
    $w = $this->w;
    $flow = RolloutPieces::flow($w->a, $w->clientOwnerA);
    $export = fn (): array => PieceParts::hashes(app(PortableExporter::class)->export($w->a, 'flow', $flow->publicId()));
    $before = $export();
    RolloutPieces::in($w->a, function (): void {
        Template::query()->where('name', 'Consejos')->firstOrFail()->forceFill(['subject' => 'Tres consejos para ti'])->save();
    });
    expect(array_keys(array_diff_assoc($export(), $before)))->toBe(['message/tips/subject']);

    $segment = RolloutPieces::segment($w->a);
    $hashes = fn (): array => PieceParts::hashes(app(PortableExporter::class)->export($w->a, 'segment', $segment->publicId()));
    $before = $hashes();
    RolloutPieces::in($w->a, fn () => Segment::query()->findOrFail($segment->id)->forceFill(['definition' => ['op' => 'and', 'conditions' => [
        ['type' => 'attribute', 'field' => 'country', 'operator' => 'eq', 'value' => 'CO'], ['type' => 'purchase', 'field' => 'orders_count', 'operator' => 'gte', 'value' => 5]]]])->save());
    // Cambiar «3 compras» por «5» es un cambio de esa condición, no una que se quita y otra que se pone; el orden no importa.
    expect(array_keys(array_diff_assoc($hashes(), $before)))->toBe(['rule/purchase:orders_count#1'])->and(array_keys($before))->toBe(array_keys($hashes()));
});

it('si el negocio cambia de nombre, de sitio o de color, su pieza sigue siendo la misma', function () {
    $w = $this->w;
    $id = RolloutPieces::widget($w->b)->publicId();
    $trace = app(PortableExporter::class)->trace($w->b, 'widget', $id);
    $w->b->forceFill(['name' => 'Café de la Sierra', 'brand_kit' => ['color' => '#0F766E']])->save();
    $was = fn (array $who): array => PieceParts::of(app(PortableExporter::class)->trace($w->b->refresh(), 'widget', $id, was: $who)['bundle']);
    expect($was([]))->not->toBe(PieceParts::of($trace['bundle']))->and($was($trace['who']))->toBe(PieceParts::of($trace['bundle']));
});
