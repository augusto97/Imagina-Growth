<?php

use App\Domain\Commerce\Models\Product;
use App\Domain\Reviews\Models\ProductQuestion;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Support\GoogleReviewsFeed;
use App\Domain\Reviews\Support\ProductQa;
use App\Domain\Sites\Support\PluginRelease;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Preguntas de la ficha y feed de reseñas para Google (0.56.0; hub/CLAUDE.md §4): las dos tiendas tienen el producto 88;
 * las preguntas de A nunca se ven, se cambian ni se mandan desde B, el comando de A solo lleva las de A, el agente de B
 * no lee las de A y el feed de cada token solo trae las reseñas de su espacio de trabajo.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->commands = [];
    $site = function (Request $request) {
        $this->commands[] = ['url' => $request->url(), 'command' => $request['command'], 'args' => $request['args']];

        return Http::response(['ok' => true, 'data' => ['count' => count($request['args']['items'] ?? [])]]);
    };
    Http::fake(['tienda-a.co/*' => $site, 'tienda-b.co/*' => $site]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$site, $secret] = $this->connectedSite($ws, "tienda-{$k}.co");
        $site->forceFill(['plugin_version' => PluginRelease::PRODUCT_QA])->save();
        $this->postSigned($site, $secret, [
            $this->envelope($site, 'catalog.product_upserted', ['product_id' => '88', 'type' => 'simple', 'name' => "Pintura {$k}", 'sku' => "SKU-{$k}", 'permalink' => "https://tienda-{$k}.co/p/88", 'price' => '1000.00', 'stock_status' => 'instock', 'status' => 'publish', 'hash' => str_repeat($k, 32)]),
        ])->assertSuccessful();
        $this->{$k} = (object) compact('owner', 'ws', 'site', 'secret');
    }
    $this->runWorker();
    foreach (['a', 'b'] as $k) {
        $t = $this->{$k};
        $t->product = app(CurrentWorkspace::class)->run($t->ws, fn () => Product::query()->where('external_id', '88')->firstOrFail());
        $t->api = "/api/w/{$t->ws->publicId()}/reviews/questions";
        $t->question = $this->actingAs($t->owner)->postJson($t->api, ['product_id' => $t->product->publicId(), 'question' => "¿Pregunta de {$k}?", 'answer' => "Respuesta de {$k}.", 'status' => 'published'])
            ->assertCreated()->json('id');
        app(CurrentWorkspace::class)->run($t->ws, fn () => Review::query()->create([
            'workspace_id' => $t->ws->id, 'site_id' => $t->site->id, 'external_product_id' => '88', 'source' => 'request', 'status' => 'published',
            'published_at' => now(), 'rating' => 5, 'author_name' => 'Ana R.', 'body' => "Reseña de la tienda {$k}",
        ]));
    }
});

it('la lista, la búsqueda y los cambios de B nunca tocan las preguntas de A', function () {
    $b = $this->b;
    $list = $this->actingAs($b->owner)->getJson($b->api)->assertOk();
    expect(json_encode($list->json()))->toContain('de b')->not->toContain('de a');
    $this->actingAs($b->owner)->getJson($b->api.'?product='.$this->a->product->publicId())->assertOk()->assertJsonCount(0, 'data');
    expect(collect($this->actingAs($b->owner)->getJson($b->api.'/products?q=pintura')->json('data'))->pluck('id')->all())->toBe([$b->product->publicId()]);

    $this->actingAs($b->owner)->putJson($b->api.'/'.$this->a->question, ['status' => 'hidden'])->assertNotFound();
    $this->actingAs($b->owner)->deleteJson($b->api.'/'.$this->a->question)->assertNotFound();
    $this->actingAs($b->owner)->postJson($b->api.'/reorder', ['product_id' => $this->a->product->publicId(), 'ids' => [$this->a->question]])->assertNotFound();
    $this->actingAs($b->owner)->postJson($b->api, ['product_id' => $this->a->product->publicId(), 'question' => '¿Me cuelo?'])->assertNotFound();
    // El dueño de B tampoco entra por la URL de A.
    $this->actingAs($b->owner)->getJson($this->a->api)->assertNotFound();

    expect(app(CurrentWorkspace::class)->run($this->a->ws, fn () => ProductQuestion::query()->pluck('question')->all()))->toBe(['¿Pregunta de a?']);
});

it('el comando de cada tienda solo lleva sus preguntas y va a su sitio', function () {
    $sets = array_values(array_filter($this->commands, fn ($c) => $c['command'] === 'product.qa.set'));
    expect($sets)->toHaveCount(2);
    foreach ([0 => 'a', 1 => 'b'] as $i => $k) {
        expect($sets[$i]['url'])->toContain("tienda-{$k}.co")
            ->and($sets[$i]['args']['items'])->toBe([['id' => $this->{$k}->question, 'q' => "¿Pregunta de {$k}?", 'a' => "Respuesta de {$k}."]]);
    }
    expect(app(CurrentWorkspace::class)->run($this->b->ws, fn () => ProductQa::forAgent($this->b->ws, $this->b->site, ['88'], 10)))
        ->toBe(['88' => [['pregunta' => '¿Pregunta de b?', 'respuesta' => 'Respuesta de b.']]]);
    // Con el sitio de A, B no lee nada (el producto 88 de A es de otro espacio de trabajo).
    expect(app(CurrentWorkspace::class)->run($this->b->ws, fn () => ProductQa::forAgent($this->b->ws, $this->a->site, ['88'], 10)))->toBe([]);
});

it('el feed de cada token solo trae las reseñas de su espacio de trabajo', function () {
    foreach (['a' => 'b', 'b' => 'a'] as $mine => $theirs) {
        $state = GoogleReviewsFeed::enable($this->{$mine}->ws);
        $xml = $this->get((string) parse_url(GoogleReviewsFeed::url((string) $state['token']), PHP_URL_PATH))->assertOk()->streamedContent();
        expect($xml)->toContain("Reseña de la tienda {$mine}")->toContain("https://tienda-{$mine}.co/p/88")->toContain("SKU-{$mine}")
            ->not->toContain("tienda {$theirs}")->not->toContain("SKU-{$theirs}");
        expect(GoogleReviewsFeed::stats($this->{$mine}->ws->id))->toBe(['reviews' => 1, 'products' => 1, 'with_gtin' => 0]);
    }
    // Rotar el de A no cambia el de B.
    $b = GoogleReviewsFeed::state($this->b->ws->fresh());
    GoogleReviewsFeed::rotate($this->a->ws);
    expect(GoogleReviewsFeed::state($this->b->ws->fresh()))->toBe($b)
        ->and(GoogleReviewsFeed::resolve((string) $b['token'])?->id)->toBe($this->b->ws->id);
});
