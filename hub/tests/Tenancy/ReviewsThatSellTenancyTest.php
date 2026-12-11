<?php

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Reviews\Actions\RefreshProductReviewSummaries;
use App\Domain\Reviews\Http\Public\OpenReviewController;
use App\Domain\Reviews\Models\ProductReviewSummary;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Support\PublicReviewCache;
use App\Domain\Reviews\Support\ReviewSettings;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * «Reseñas que venden» (0.34.0, W10; hub/CLAUDE.md §4): el resumen con IA del producto 88 de un espacio de trabajo
 * nunca sale en la ficha del 88 de otro, el resumen de uno solo lee sus reseñas, «Escribir reseña» solo abre productos
 * del catálogo del sitio de esa clave y los interruptores de uno no cambian al otro.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$site, $secret] = $this->connectedSite($ws, "tienda-{$k}.co");
        $this->{$k} = (object) compact('owner', 'ws', 'site', 'secret');
        $product = $k === 'a' ? '88' : '77';
        $this->postSigned($site, $secret, [
            $this->envelope($site, 'catalog.product_upserted', ['product_id' => $product, 'type' => 'simple', 'name' => "Producto {$k}", 'slug' => "p-{$k}", 'sku' => "SKU-{$k}", 'price' => '1000.00', 'stock_status' => 'instock', 'status' => 'publish', 'category_ids' => [], 'hash' => str_repeat($k, 32)]),
        ])->assertSuccessful();
        app(CurrentWorkspace::class)->run($ws, function () use ($ws, $site, $k) {
            foreach ([5, 4, 5] as $i => $rating) {
                Review::query()->create([
                    'workspace_id' => $ws->id, 'site_id' => $site->id, 'external_product_id' => '88', 'source' => 'request',
                    'status' => 'published', 'published_at' => now(), 'rating' => $rating, 'author_name' => 'Ana R.',
                    'body' => "Reseña {$i} de la tienda {$k}",
                ]);
            }
        });
    }
    $this->runWorker();
});

it('el resumen del 88 de A solo lee las reseñas de A y no sale en la ficha del 88 de B', function () {
    $ai = FakeAiGateway::install()->replyJson(['resumen' => 'Lo que dicen en A.', 'lo_bueno' => [], 'lo_malo' => []]);
    ReviewSettings::save($this->b->ws, array_replace_recursive(ReviewSettings::defaults(), ['storefront' => ['ai_summary' => false]]));

    expect(app(RefreshProductReviewSummaries::class)->handle($this->a->ws))->toMatchArray(['written' => 1])
        ->and(app(RefreshProductReviewSummaries::class)->handle($this->b->ws))->toMatchArray(['written' => 0, 'skipped' => 'off'])
        ->and($ai->requests)->toHaveCount(1);
    $sent = (string) $ai->requests[0]['request']->messages[0]['content'];
    expect($sent)->toContain('tienda a')->not->toContain('tienda b');

    expect($this->getJson('/p/'.$this->a->site->public_key.'/reviews?product_id=88')->json('ai_summary.text'))->toBe('Lo que dicen en A.')
        ->and($this->getJson('/p/'.$this->b->site->public_key.'/reviews?product_id=88')->json('ai_summary'))->toBeNull()
        ->and(app(CurrentWorkspace::class)->run($this->b->ws, fn () => ProductReviewSummary::query()->count()))->toBe(0);

    // Aun con el interruptor de B encendido, la fila de A no aparece en B.
    ReviewSettings::save($this->b->ws, ReviewSettings::defaults());
    PublicReviewCache::bump($this->b->site->id);
    expect($this->getJson('/p/'.$this->b->site->public_key.'/reviews?product_id=88')->json('ai_summary'))->toBeNull();
});

it('«Escribir reseña» con la clave de A no abre un producto de B y la reseña queda en A', function () {
    $this->get('/r/escribir/'.$this->a->site->public_key.'?p=77')->assertNotFound();
    $this->get('/r/escribir/'.$this->b->site->public_key.'?p=88')->assertNotFound();

    $this->post('/r/escribir/'.$this->a->site->public_key.'?p=88', [
        't' => OpenReviewController::stamp($this->a->site, time() - 10), 'rating' => 4, 'author_name' => 'Pedro', 'body' => 'Bien',
    ])->assertRedirect();
    // La marca de tiempo de A no sirve en B (se agradece sin guardar).
    $this->post('/r/escribir/'.$this->b->site->public_key.'?p=77', [
        't' => OpenReviewController::stamp($this->a->site, time() - 10), 'rating' => 4, 'author_name' => 'Pedro', 'body' => 'Bien',
    ])->assertRedirect();

    expect(app(CurrentWorkspace::class)->run($this->a->ws, fn () => Review::query()->where('status', 'pending')->count()))->toBe(1)
        ->and(app(CurrentWorkspace::class)->run($this->b->ws, fn () => Review::query()->where('status', 'pending')->count()))->toBe(0);

    // Apagar «Escribir reseña» en B no lo apaga en A.
    $api = '/api/w/'.$this->b->ws->publicId().'/reviews/settings';
    $settings = $this->actingAs($this->b->owner)->getJson($api)->assertOk()->json('settings');
    $settings['storefront'] = ['ai_summary' => false, 'write' => false];
    $this->actingAs($this->b->owner)->putJson($api, $settings)->assertOk();
    $this->get('/r/escribir/'.$this->b->site->public_key.'?p=77')->assertNotFound();
    $this->get('/r/escribir/'.$this->a->site->public_key.'?p=88')->assertOk();
    expect($this->getJson('/p/'.$this->a->site->public_key.'/reviews?product_id=88')->json('write_url'))->not->toBeNull();
});
