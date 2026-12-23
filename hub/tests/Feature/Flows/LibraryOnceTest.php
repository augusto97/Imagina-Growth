<?php

use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Models\Flow;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Instalar dos veces la misma automatización lista (0.84.0, revisión M11): dos clics, dos pestañas o una lista vieja dejaban
 * dos «Carrito abandonado» activos y cada carrito recibía el mismo mensaje dos veces. Ahora la segunda vez se abre la que ya
 * está; para tener otra a propósito está «Duplicar».
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->fakeCoupons();
});

it('la segunda vez devuelve la que ya está, sin crear otra ni cambiarla', function () {
    $first = $this->actingAs($this->owner)->postJson($this->api('/library/post_purchase'), ['activate' => false])->assertCreated();
    expect($first->json('existing'))->toBeFalse();
    Flow::findByPublicId((string) $first->json('id'))->update(['name' => 'Mi poscompra']);

    $again = $this->actingAs($this->owner)->postJson($this->api('/library/post_purchase'), ['activate' => true])->assertOk();

    // Era un borrador que alguien puede estar cambiando: activarlo es decisión suya, desde su pantalla.
    expect($again->json('id'))->toBe($first->json('id'))
        ->and($again->json('existing'))->toBeTrue()
        ->and($again->json('activated'))->toBeFalse()
        ->and($again->json('name'))->toBe('Mi poscompra')
        ->and($again->json('status'))->toBe('draft')
        ->and(Flow::query()->where('template_key', 'post_purchase')->count())->toBe(1);
});

it('dos clics en «Activar» dejan una sola activa', function () {
    $first = $this->actingAs($this->owner)->postJson($this->api('/library/abandoned_cart'), ['activate' => true])->assertCreated();
    $again = $this->actingAs($this->owner)->postJson($this->api('/library/abandoned_cart'), ['activate' => true])->assertOk();

    expect($first->json('activated'))->toBeTrue()
        ->and($again->json('activated'))->toBeTrue()
        ->and($again->json('id'))->toBe($first->json('id'))
        ->and(Flow::query()->where('template_key', 'abandoned_cart')->where('status', Flow::ACTIVE)->count())->toBe(1);
});

it('si ya hay varias de antes, abre la que está trabajando', function () {
    $draft = $this->actingAs($this->owner)->postJson($this->api('/library/post_purchase'), ['activate' => false])->json('id');
    $active = Flow::findByPublicId((string) $draft)->replicate()->fill(['status' => Flow::ACTIVE]);
    $active->save();

    expect($this->actingAs($this->owner)->postJson($this->api('/library/post_purchase'), ['activate' => false])->assertOk()->json('id'))->toBe($active->publicId())
        ->and(collect($this->actingAs($this->owner)->getJson($this->api('/library'))->json('data'))->firstWhere('key', 'post_purchase')['created_flow_id'])->toBe($active->publicId());
});

it('una archivada no cuenta: se puede volver a instalar', function () {
    $first = $this->actingAs($this->owner)->postJson($this->api('/library/post_purchase'), ['activate' => false])->json('id');
    Flow::findByPublicId((string) $first)->update(['status' => Flow::ARCHIVED]);

    expect($this->actingAs($this->owner)->postJson($this->api('/library/post_purchase'), ['activate' => false])->assertCreated()->json('id'))->not->toBe($first);
});

it('la revisión y la creación van bajo el mismo candado del negocio', function () {
    $key = RedisKey::for($this->ws->id, 'flow-library:post_purchase');
    $free = null;
    Flow::creating(function () use ($key, &$free): void {
        $free = Cache::lock($key, 5)->get();
    });
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(CreateFlowFromLibrary::class)->handle('post_purchase', false, $this->owner->id));

    expect($free)->toBeFalse()->and(Cache::lock($key, 5)->get())->toBeTrue();
});
