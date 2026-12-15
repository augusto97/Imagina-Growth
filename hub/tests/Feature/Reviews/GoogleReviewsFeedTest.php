<?php

use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Projectors\CatalogProjector;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Support\GoogleReviewsFeed;
use App\Domain\Reviews\Support\GoogleReviewsFeedXml;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Reviews\Support\ReviewsFixtures;

/*
 * El feed de reseñas para Google Shopping (0.56.0, modulos.md M15) y el GTIN del catálogo (evento v15): el XML 2.4 de
 * «Product Reviews» con solo las reseñas publicadas de productos publicados, el autor como se muestra en la tienda y sin
 * correos ni teléfonos; un token aleatorio que se enciende, se rota y se apaga (404) y una hora de caché pública.
 */

uses(ReviewsFixtures::class);

beforeEach(function () {
    $this->reviewsSetUp();
    $this->api = "/api/w/{$this->ws->publicId()}/reviews";
    $this->mk = fn (array $a) => $this->reviewsInWs(fn () => Review::query()->create($a + [
        'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_product_id' => '88', 'source' => 'request',
        'status' => 'published', 'published_at' => now(), 'author_name' => 'Ana R.', 'verified_buyer' => true, 'rating' => 5,
    ]));
    // El 88 con GTIN (v15) y una marca; un borrador con ficha.
    $this->postSigned($this->site, $this->secret, [
        $this->envelope($this->site, 'catalog.product_upserted', ['product_id' => '88', 'type' => 'simple', 'name' => 'Pintura Azul 1 galón', 'slug' => 'pintura-azul', 'sku' => 'PNT-AZ-1G', 'permalink' => 'https://tienda.co/p/pintura-azul', 'brand' => 'Pintuco', 'gtin' => '7702011012345', 'price' => '150000.00', 'stock_status' => 'instock', 'status' => 'publish', 'category_ids' => ['12'], 'hash' => str_repeat('c', 32)], ['schema_version' => 15]),
        $this->envelope($this->site, 'catalog.product_upserted', ['product_id' => '95', 'type' => 'simple', 'name' => 'Brocha (borrador)', 'permalink' => 'https://tienda.co/p/brocha', 'price' => '9000.00', 'stock_status' => 'instock', 'status' => 'draft', 'category_ids' => [], 'hash' => str_repeat('d', 32)], ['schema_version' => 15]),
    ])->assertSuccessful();
    $this->runWorker();
});

/** Enciende el feed por la API y devuelve la ruta pública (sin el dominio). */
function gfeedEnable($test): string
{
    $url = $test->actingAs($test->owner)->putJson($test->api.'/google-feed', ['enabled' => true])->assertOk()
        ->assertJsonPath('google_feed.enabled', true)->json('google_feed.url');
    expect($url)->toMatch('#/feeds/google-reviews/grf_[a-f0-9]{40}\.xml$#');

    return (string) parse_url($url, PHP_URL_PATH);
}

function gfeedXml($test, string $path): DOMXPath
{
    $res = $test->get($path)->assertOk()
        ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
        ->assertHeader('X-Robots-Tag', 'noindex');
    expect($res->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=3600');
    $test->gfeedRaw = $res->streamedContent();
    $dom = new DOMDocument;
    expect($dom->loadXML($test->gfeedRaw))->toBeTrue();

    return new DOMXPath($dom);
}

it('v15: el catálogo guarda el GTIN; un evento sin gtin no lo borra y uno inválido lo deja vacío', function () {
    $gtin = fn (string $id) => $this->reviewsInWs(fn () => Product::query()->where('external_id', $id)->value('gtin'));
    expect($gtin('88'))->toBe('7702011012345')->and($gtin('91'))->toBeNull();

    $base = ['product_id' => '88', 'type' => 'simple', 'name' => 'Pintura Azul 1 galón', 'price' => '150000.00', 'stock_status' => 'instock', 'status' => 'publish'];
    // Un plugin anterior (v14) no manda `gtin`: se conserva.
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'catalog.product_upserted', $base + ['hash' => str_repeat('e', 32)], ['schema_version' => 14, 'occurred_at' => now()->addMinute()->toIso8601String()])])->assertSuccessful();
    $this->runWorker();
    expect($gtin('88'))->toBe('7702011012345');

    // null lo borra.
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'catalog.product_upserted', $base + ['gtin' => null, 'hash' => str_repeat('f', 32)], ['schema_version' => 15, 'occurred_at' => now()->addMinutes(2)->toIso8601String()])])->assertSuccessful();
    $this->runWorker();
    expect($gtin('88'))->toBeNull();

    // La proyección tampoco guarda un valor que no sea de 8 a 14 dígitos (el esquema ya lo rechaza en la entrada).
    expect(CatalogProjector::gtin('7702-011'))->toBeNull()
        ->and(CatalogProjector::gtin(' 00012345678905 '))->toBe('00012345678905')
        ->and(CatalogProjector::gtin(7702011012345))->toBeNull();
});

it('el feed lleva solo las reseñas publicadas de productos publicados, en el formato 2.4 y sin datos personales', function () {
    $a = ($this->mk)(['title' => 'Cubre bien', 'body' => 'Cubre en una mano. Escríbeme a ana@ejemplo.com o al +57 300 123 4567', 'media' => [
        ['url' => 'https://cdn.ejemplo.com/foto-1.jpg', 'type' => 'image'],
        ['url' => 'https://cdn.ejemplo.com/video.mp4', 'type' => 'video'],
    ]]);
    $anon = ($this->mk)(['rating' => 2, 'title' => 'Llegó tarde', 'body' => null, 'author_name' => null, 'verified_buyer' => false, 'source' => 'widget']);
    ($this->mk)(['body' => 'Pendiente de moderar', 'status' => 'pending', 'published_at' => null]);
    ($this->mk)(['body' => 'Rechazada', 'status' => 'rejected', 'published_at' => null]);
    ($this->mk)(['body' => 'Del rodillo sin ficha', 'external_product_id' => '91']);
    ($this->mk)(['body' => 'De la brocha en borrador', 'external_product_id' => '95']);
    ($this->mk)(['body' => 'De la tienda', 'external_product_id' => null]);
    ($this->mk)(['body' => null, 'title' => null, 'source' => 'woocommerce', 'external_review_id' => '901']);
    // La reseña de A ganó puntos: va marcada como incentivada.
    DB::table('loyalty_ledger')->insert([
        'id' => strtolower((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => strtolower((string) Str::ulid()), 'kind' => 'points',
        'delta' => 50, 'balance_after' => 50, 'reason' => 'review', 'status' => 'confirmed', 'ref_type' => 'review', 'ref_id' => $a->publicId(),
        'idempotency_key' => 'review:'.$a->id, 'created_at' => now(),
    ]);

    $x = gfeedXml($this, gfeedEnable($this));
    expect($x->evaluate('string(/feed/version)'))->toBe('2.4')
        ->and($x->evaluate('string(/feed/@xsi:noNamespaceSchemaLocation)'))->toBe(GoogleReviewsFeedXml::SCHEMA_URL)
        ->and($x->evaluate('string(/feed/publisher/name)'))->toBe('Pinturas La 14')
        ->and($x->query('/feed/reviews/review')->length)->toBe(2);

    $r = '/feed/reviews/review[review_id="'.$a->publicId().'"]';
    // El orden de la secuencia del XSD.
    $children = array_map(fn ($n) => $n->nodeName, iterator_to_array($x->query($r.'/*')));
    expect($children)->toBe(['review_id', 'reviewer', 'review_timestamp', 'title', 'content', 'review_url', 'reviewer_images', 'ratings', 'products', 'is_verified_purchase', 'is_incentivized_review', 'collection_method'])
        ->and($x->evaluate("string({$r}/reviewer/name)"))->toBe('Ana R.')
        ->and($x->evaluate("string({$r}/reviewer/name/@is_anonymous)"))->toBe('')
        ->and($x->evaluate("string({$r}/review_timestamp)"))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/')
        ->and($x->evaluate("string({$r}/title)"))->toBe('Cubre bien')
        ->and($x->evaluate("string({$r}/content)"))->toContain('Cubre en una mano.')->not->toContain('ana@ejemplo.com')->not->toContain('300 123')
        ->and($x->evaluate("string({$r}/review_url)"))->toBe('https://tienda.co/p/pintura-azul')
        ->and($x->evaluate("string({$r}/review_url/@type)"))->toBe('group')
        ->and($x->query("{$r}/reviewer_images/reviewer_image")->length)->toBe(1)
        ->and($x->evaluate("string({$r}/reviewer_images/reviewer_image/url)"))->toBe('https://cdn.ejemplo.com/foto-1.jpg')
        ->and($x->evaluate("string({$r}/ratings/overall)"))->toBe('5')
        ->and($x->evaluate("string({$r}/ratings/overall/@min)"))->toBe('1')
        ->and($x->evaluate("string({$r}/ratings/overall/@max)"))->toBe('5')
        ->and($x->evaluate("string({$r}/products/product/product_ids/gtins/gtin)"))->toBe('7702011012345')
        ->and($x->evaluate("string({$r}/products/product/product_ids/skus/sku)"))->toBe('PNT-AZ-1G')
        ->and($x->evaluate("string({$r}/products/product/product_ids/brands/brand)"))->toBe('Pintuco')
        ->and($x->evaluate("string({$r}/products/product/product_name)"))->toBe('Pintura Azul 1 galón')
        ->and($x->evaluate("string({$r}/products/product/product_url)"))->toBe('https://tienda.co/p/pintura-azul')
        ->and($x->evaluate("string({$r}/is_verified_purchase)"))->toBe('true')
        ->and($x->evaluate("string({$r}/is_incentivized_review)"))->toBe('true')
        ->and($x->evaluate("string({$r}/collection_method)"))->toBe('post_fulfillment');

    // Sin autor: anónima; sin texto, el título va como contenido; escrita sola en la tienda.
    $b = '/feed/reviews/review[review_id="'.$anon->publicId().'"]';
    expect($x->evaluate("string({$b}/reviewer/name/@is_anonymous)"))->toBe('true')
        ->and($x->query("{$b}/title")->length)->toBe(0)
        ->and($x->evaluate("string({$b}/content)"))->toBe('Llegó tarde')
        ->and($x->evaluate("string({$b}/is_verified_purchase)"))->toBe('false')
        ->and($x->query("{$b}/is_incentivized_review")->length)->toBe(0)
        ->and($x->evaluate("string({$b}/collection_method)"))->toBe('unsolicited');

    expect($this->gfeedRaw)->not->toContain('Pendiente de moderar')->not->toContain('Rechazada')->not->toContain('rodillo')
        ->not->toContain('brocha')->not->toContain('De la tienda')->not->toContain('@')->not->toContain('contact');

    // Lo que dice la pantalla: 2 reseñas de 1 producto, con GTIN.
    $this->actingAs($this->owner)->getJson($this->api.'/settings')->assertOk()
        ->assertJsonPath('options.google_feed.enabled', true)
        ->assertJsonPath('options.google_feed.stats', ['reviews' => 2, 'products' => 1, 'with_gtin' => 1])
        ->assertJsonPath('options.google_feed.min_for_stars', 50);
});

it('sin reseñas el feed sigue siendo válido: sin el bloque `reviews`', function () {
    $x = gfeedXml($this, gfeedEnable($this));
    expect($x->query('/feed/reviews')->length)->toBe(0)->and($x->evaluate('string(/feed/version)'))->toBe('2.4');
});

it('token inventado, apagado o rotado: 404; encender de nuevo conserva la URL', function () {
    ($this->mk)(['body' => 'Muy buena']);
    $this->get('/feeds/google-reviews/grf_'.str_repeat('a', 40).'.xml')->assertNotFound();
    $this->get('/feeds/google-reviews/nada.xml')->assertNotFound();

    $path = gfeedEnable($this);
    $this->get($path)->assertOk();

    $this->actingAs($this->owner)->putJson($this->api.'/google-feed', ['enabled' => false])->assertOk()->assertJsonPath('google_feed.enabled', false);
    $this->get($path)->assertNotFound();
    expect(gfeedEnable($this))->toBe($path);

    $rotated = $this->actingAs($this->owner)->postJson($this->api.'/google-feed/rotate')->assertOk()->json('google_feed.url');
    $this->get($path)->assertNotFound();
    $this->get((string) parse_url($rotated, PHP_URL_PATH))->assertOk();

    // El cambio queda en el registro de actividad.
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->whereIn('action', ['reviews.google_feed_enabled', 'reviews.google_feed_disabled', 'reviews.google_feed_rotated'])->pluck('action')->all())
        ->toBe(['reviews.google_feed_enabled', 'reviews.google_feed_disabled', 'reviews.google_feed_enabled', 'reviews.google_feed_rotated']);
});

it('guardar los ajustes de reseñas no apaga el feed; un negocio cerrado no lo sirve', function () {
    $path = gfeedEnable($this);
    $settings = $this->actingAs($this->owner)->getJson($this->api.'/settings')->json('settings');
    $this->actingAs($this->owner)->putJson($this->api.'/settings', $settings)->assertOk()->assertJsonPath('options.google_feed.enabled', true);
    $this->get($path)->assertOk();

    $this->ws->forceFill(['status' => WorkspaceClosure::STATUS])->save();
    $this->get($path)->assertNotFound();
});

it('solo quien maneja marketing ve la URL y la cambia', function () {
    gfeedEnable($this);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson($this->api.'/settings')->assertOk()
        ->assertJsonPath('options.google_feed.enabled', true)->assertJsonPath('options.google_feed.url', null);
    $this->actingAs($viewer)->putJson($this->api.'/google-feed', ['enabled' => false])->assertForbidden();
    $this->actingAs($viewer)->postJson($this->api.'/google-feed/rotate')->assertForbidden();
    expect(GoogleReviewsFeed::state($this->ws->fresh())['enabled'])->toBeTrue();
});
