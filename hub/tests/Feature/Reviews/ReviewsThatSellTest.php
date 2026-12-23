<?php

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Reviews\Actions\RefreshProductReviewSummaries;
use App\Domain\Reviews\Http\Public\OpenReviewController;
use App\Domain\Reviews\Jobs\RefreshProductReviewSummariesJob;
use App\Domain\Reviews\Models\ProductReviewSummary;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Support\PublicReviewCache;
use App\Domain\Reviews\Support\ReviewSettings;
use App\Support\Net\ClientIp;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Reviews\Support\ReviewsFixtures;

/*
 * «Reseñas que venden» (0.34.0, revisión de módulos W10, modulos.md M15): el resumen con IA en la ficha (escrito con
 * las reseñas reales y sin cifras inventadas), los filtros «Con fotos» y por estrellas, «Escribir reseña» con su
 * formulario público y la marca del negocio en las páginas de reseñas.
 */

uses(ReviewsFixtures::class);

beforeEach(function () {
    $this->reviewsSetUp();
    Storage::fake('local');
    $this->key = $this->site->public_key;
    $this->mkReview = fn (array $a) => $this->reviewsInWs(fn () => Review::query()->create($a + [
        'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_product_id' => '88', 'source' => 'request',
        'status' => 'published', 'published_at' => now(), 'author_name' => 'Ana R.', 'verified_buyer' => true,
    ]));
    $this->threeReviews = function () {
        ($this->mkReview)(['rating' => 5, 'title' => 'Cubre bien', 'body' => 'Cubre en una sola mano y seca rápido.']);
        ($this->mkReview)(['rating' => 5, 'body' => 'El color es igual al de la foto, rinde mucho.']);
        ($this->mkReview)(['rating' => 3, 'body' => 'Buen color pero el olor es fuerte. Escríbeme a ana@ejemplo.com']);
    };
});

function sellSummaryJson(string $text = 'Los clientes destacan que cubre bien y rinde mucho.'): array
{
    return ['resumen' => $text, 'lo_bueno' => ['Cubre en una mano', 'Rinde mucho', 'Rinde mucho'], 'lo_malo' => ['Olor fuerte']];
}

it('escribe el resumen con IA solo con las reseñas reales, sin datos personales, y lo publica en la ficha', function () {
    ($this->threeReviews)();
    ($this->mkReview)(['rating' => 1, 'body' => 'Pendiente', 'status' => 'pending']);
    $ai = FakeAiGateway::install()->replyJson(sellSummaryJson());

    $out = app(RefreshProductReviewSummaries::class)->handle($this->ws);
    expect($out)->toBe(['written' => 1, 'removed' => 0, 'skipped' => null, 'pending' => 0])
        ->and($ai->requests)->toHaveCount(1);
    $request = $ai->requests[0]['request'];
    $sent = (string) $request->messages[0]['content'];
    expect($request->feature)->toBe('review_summary')
        ->and($sent)->toContain('seca rápido')->not->toContain('ana@ejemplo.com')->not->toContain('Ana R.')->not->toContain('Pendiente')
        ->and($sent)->toContain('"total_resenas":3');

    $summary = $this->reviewsInWs(fn () => ProductReviewSummary::query()->sole());
    expect($summary->external_product_id)->toBe('88')->and($summary->reviews_count)->toBe(3)
        ->and($summary->positives)->toBe(['Cubre en una mano', 'Rinde mucho'])->and($summary->negatives)->toBe(['Olor fuerte']);

    $res = $this->getJson("/p/{$this->key}/reviews?product_id=88")->assertOk();
    expect($res->json('ai_summary'))->toMatchArray(['text' => 'Los clientes destacan que cubre bien y rinde mucho.', 'positives' => ['Cubre en una mano', 'Rinde mucho'], 'negatives' => ['Olor fuerte'], 'count' => 3])
        ->and($this->getJson("/p/{$this->key}/reviews?product_id=88&page=2")->json('ai_summary'))->toBeNull()
        ->and($this->getJson("/p/{$this->key}/reviews?product_id=91")->json('ai_summary'))->toBeNull();

    // Sin cambios en las reseñas no vuelve a llamar a la IA.
    expect(app(RefreshProductReviewSummaries::class)->handle($this->ws))->toBe(['written' => 0, 'removed' => 0, 'skipped' => null, 'pending' => 0])
        ->and($ai->requests)->toHaveCount(1);
});

it('no publica un resumen con cifras inventadas ni uno de plantilla', function () {
    ($this->threeReviews)();
    // Dos veces una cifra que no está en las reseñas: no hay resumen (nunca una plantilla en la ficha).
    FakeAiGateway::install()->replyJson(sellSummaryJson('El 97% de los clientes lo recomienda.'))->replyJson(sellSummaryJson('El 97% lo recomienda.'));

    expect(app(RefreshProductReviewSummaries::class)->handle($this->ws))->toMatchArray(['written' => 0])
        ->and($this->reviewsInWs(fn () => ProductReviewSummary::query()->count()))->toBe(0)
        ->and($this->getJson("/p/{$this->key}/reviews?product_id=88")->json('ai_summary'))->toBeNull();
});

it('por vuelta escribe hasta el límite o el tiempo y dice cuántos quedan para la siguiente', function () {
    ($this->threeReviews)();
    foreach (['Rinde bien.', 'Buen color.', 'Seca rápido.'] as $body) {
        ($this->mkReview)(['rating' => 5, 'body' => $body, 'external_product_id' => '91']);
    }
    $ai = FakeAiGateway::install()->replyJson(sellSummaryJson())->replyJson(sellSummaryJson());

    // Sin tiempo no pide nada y los dos quedan para después.
    expect(app(RefreshProductReviewSummaries::class)->handle($this->ws, RefreshProductReviewSummaries::MAX_PER_RUN, 0))
        ->toBe(['written' => 0, 'removed' => 0, 'skipped' => null, 'pending' => 2])
        ->and($ai->requests)->toHaveCount(0);
    // Con el límite en 1 escribe uno y queda el otro; la siguiente vuelta lo termina.
    expect(app(RefreshProductReviewSummaries::class)->handle($this->ws, 1))->toMatchArray(['written' => 1, 'pending' => 1])
        ->and(app(RefreshProductReviewSummaries::class)->handle($this->ws))->toMatchArray(['written' => 1, 'pending' => 0])
        ->and($this->reviewsInWs(fn () => ProductReviewSummary::query()->count()))->toBe(2);
    // El trabajo de la cola cabe en el retry_after de su conexión y avanza por partes.
    expect((new RefreshProductReviewSummariesJob($this->ws->id))->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'))
        ->and(RefreshProductReviewSummariesJob::BUDGET_SECONDS)->toBeLessThan((new RefreshProductReviewSummariesJob($this->ws->id))->timeout);
});

it('borra el resumen cuando el producto ya no llega al mínimo y no escribe con el interruptor apagado o sin IA', function () {
    ($this->threeReviews)();
    $ai = FakeAiGateway::install()->replyJson(sellSummaryJson())->replyJson(sellSummaryJson());
    app(RefreshProductReviewSummaries::class)->handle($this->ws);

    // Apagado: no escribe nada nuevo y la ficha no lo muestra.
    ReviewSettings::save($this->ws, array_replace_recursive(ReviewSettings::defaults(), ['storefront' => ['ai_summary' => false]]));
    PublicReviewCache::bump($this->site->id);
    ($this->mkReview)(['rating' => 4, 'body' => 'Muy buena pintura.']);
    expect(app(RefreshProductReviewSummaries::class)->handle($this->ws))->toBe(['written' => 0, 'removed' => 0, 'skipped' => 'off', 'pending' => 0])
        ->and($ai->requests)->toHaveCount(1)
        ->and($this->getJson("/p/{$this->key}/reviews?product_id=88")->json('ai_summary'))->toBeNull();

    // Sin IA: tampoco.
    ReviewSettings::save($this->ws, ReviewSettings::defaults());
    $ai->enabled = false;
    config(['igr-ai.enabled' => false]);
    expect(app(RefreshProductReviewSummaries::class)->handle($this->ws))->toMatchArray(['written' => 0, 'skipped' => 'ai']);

    // Dos reseñas despublicadas: queda con 2 con texto y se borra (aunque no haya IA).
    $this->reviewsInWs(fn () => Review::query()->where('rating', '<', 5)->update(['status' => 'rejected']));
    expect(app(RefreshProductReviewSummaries::class)->handle($this->ws))->toMatchArray(['removed' => 1])
        ->and($this->reviewsInWs(fn () => ProductReviewSummary::query()->count()))->toBe(0);
});

it('igr:reviews:summaries encola la tarea por espacio de trabajo con reseñas y con --sync la corre', function () {
    ($this->threeReviews)();
    Bus::fake([RefreshProductReviewSummariesJob::class]);
    $this->artisan('igr:reviews:summaries')->assertSuccessful();
    Bus::assertDispatched(RefreshProductReviewSummariesJob::class, 1);

    FakeAiGateway::install()->replyJson(sellSummaryJson());
    $this->artisan('igr:reviews:summaries', ['--workspace' => [$this->ws->publicId()], '--sync' => true])->assertSuccessful();
    expect($this->reviewsInWs(fn () => ProductReviewSummary::query()->count()))->toBe(1);
});

it('filtra por estrellas, cuenta las que tienen fotos y da el enlace para escribir', function () {
    ($this->threeReviews)();
    ($this->mkReview)(['rating' => 4, 'body' => 'Con foto', 'media' => [['url' => 'https://tienda.co/a.jpg', 'type' => 'image']]]);

    $all = $this->getJson("/p/{$this->key}/reviews?product_id=88")->assertOk();
    expect($all->json('summary.with_media'))->toBe(1)->and($all->json('summary.count'))->toBe(4)
        ->and($all->json('reviews'))->toHaveCount(4)
        ->and($all->json('write_url'))->toBe(url('/r/escribir/'.$this->key).'?p=88');

    $five = $this->getJson("/p/{$this->key}/reviews?product_id=88&rating=5")->assertOk();
    expect(array_column($five->json('reviews'), 'rating'))->toBe([5, 5])
        ->and($five->json('summary.count'))->toBe(4);   // el resumen de estrellas no cambia con el filtro
    expect(array_column($this->getJson("/p/{$this->key}/reviews?product_id=88&with_media=1")->json('reviews'), 'body'))->toBe(['Con foto']);
    $this->getJson("/p/{$this->key}/reviews?product_id=88&rating=9")->assertOk();   // fuera de rango se ignora

    ReviewSettings::save($this->ws, array_replace_recursive(ReviewSettings::defaults(), ['storefront' => ['write' => false]]));
    PublicReviewCache::bump($this->site->id);   // lo hace el controlador de los ajustes
    expect($this->getJson("/p/{$this->key}/reviews?product_id=88")->json('write_url'))->toBeNull();
});

it('«Escribir reseña»: el formulario con la marca guarda una reseña pendiente, sin verificar y sin datos de contacto', function () {
    $this->ws->forceFill(['brand_kit' => ['color' => '#E11D48']])->save();
    $page = $this->get("/r/escribir/{$this->key}?p=88&nota=4")->assertOk()
        ->assertSee('Escribe tu reseña')->assertSee('Pintura Azul 1 galón')->assertSee('--accent: #E11D48', false)
        ->assertSee('name="website"', false)->assertHeader('X-Robots-Tag', 'noindex');
    preg_match('/name="t" value="([^"]+)"/', $page->getContent(), $m);
    expect($m[1] ?? null)->not->toBeNull();

    // La marca de tiempo de hace 10 s (un envío «humano»).
    $stamp = OpenReviewController::stamp($this->site, time() - 10);
    $this->post("/r/escribir/{$this->key}?p=88", ['t' => $stamp, 'rating' => 4, 'title' => 'Buena', 'body' => 'Me gustó el color.', 'author_name' => 'Pedro'])
        ->assertRedirect(url("/r/escribir/{$this->key}/gracias?p=88"));
    $review = $this->reviewsInWs(fn () => Review::query()->sole());
    expect($review->status)->toBe('pending')->and($review->verified_buyer)->toBeFalse()->and($review->source)->toBe('widget')
        ->and($review->contact_id)->toBeNull()->and($review->order_id)->toBeNull()->and($review->external_product_id)->toBe('88')
        ->and($review->author_name)->toBe('Pedro')->and($review->rating)->toBe(4);
    $rows = $this->chRows($this->ws, "SELECT toJSONString(properties) AS p FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'review.collected'");
    expect($rows)->toHaveCount(1)->and(json_decode($rows[0]['p'], true))->toMatchArray(['source' => 'widget', 'status' => 'pending', 'product_id' => '88'])
        ->and($rows[0]['p'])->not->toContain('Me gustó');

    $this->get("/r/escribir/{$this->key}/gracias?p=88")->assertOk()->assertSee('¡Gracias por tu reseña!')->assertSee('https://tienda.co/p/pintura-azul');
    // Sin producto: la reseña es de la tienda.
    $this->get("/r/escribir/{$this->key}")->assertOk()->assertSee('La tienda en general');
});

it('«Escribir reseña» frena a los robots y el abuso sin decirles nada', function () {
    $old = fn () => OpenReviewController::stamp($this->site, time() - 10);
    $base = ['rating' => 5, 'body' => 'Excelente', 'author_name' => 'Bot'];
    // Campo trampa, marca adulterada o envío instantáneo: las gracias, pero no se guarda.
    $this->post("/r/escribir/{$this->key}?p=88", $base + ['t' => $old(), 'website' => 'https://spam.example'])->assertRedirect();
    $stamp = $old();   // la última letra cambia siempre (si ya era «0», no sería adulterada)
    $this->post("/r/escribir/{$this->key}?p=88", $base + ['t' => substr($stamp, 0, -1).($stamp[-1] === '0' ? '1' : '0')])->assertRedirect();
    $this->post("/r/escribir/{$this->key}?p=88", $base + ['t' => OpenReviewController::stamp($this->site)])->assertRedirect();
    expect($this->reviewsInWs(fn () => Review::query()->count()))->toBe(0);

    // La página abierta por más de seis horas: se vuelve a pedir.
    $this->post("/r/escribir/{$this->key}?p=88", $base + ['t' => OpenReviewController::stamp($this->site, time() - OpenReviewController::MAX_SECONDS - 60)])
        ->assertStatus(422)->assertSee('mucho tiempo abierta');
    // Sin nombre: el error en el formulario.
    $this->post("/r/escribir/{$this->key}?p=88", ['t' => $old(), 'rating' => 5])->assertStatus(422);

    RateLimiter::clear('igr-review-open:'.$this->site->id.':'.ClientIp::key('127.0.0.1'));
    // 0.84.0: con el wifi del local opinan muchas personas desde la misma red, y el tope de un negocio no le quita el suyo a otro.
    expect(OpenReviewController::PER_HOUR)->toBe(30);
    for ($i = 0; $i < OpenReviewController::PER_HOUR; $i++) {
        $this->travel(4)->seconds();   // la ruta deja pasar 20 por minuto
        $this->post("/r/escribir/{$this->key}?p=88", $base + ['t' => $old(), 'author_name' => 'Persona '.$i])->assertRedirect();
    }
    $this->post("/r/escribir/{$this->key}?p=88", $base + ['t' => $old()])->assertStatus(429)->assertSee('Inténtalo más tarde');
    expect($this->reviewsInWs(fn () => Review::query()->where('status', 'pending')->count()))->toBe(OpenReviewController::PER_HOUR);

    [$other] = $this->connectedSite($this->workspaceFor($this->owner, 'Otro negocio'), 'otro-negocio.co');
    $this->post("/r/escribir/{$other->public_key}", $base + ['t' => OpenReviewController::stamp($other, time() - 10)])->assertRedirect();
});

it('«Escribir reseña» no abre con el botón apagado, un producto que no es de la tienda o una clave que no existe', function () {
    $this->get("/r/escribir/{$this->key}?p=999")->assertNotFound()->assertSee('Aquí no se pueden dejar reseñas');
    $this->get("/r/escribir/{$this->key}?p=../../x")->assertNotFound();
    $this->get('/r/escribir/pk_'.str_repeat('0', 32))->assertNotFound();
    ReviewSettings::save($this->ws, array_replace_recursive(ReviewSettings::defaults(), ['storefront' => ['write' => false]]));
    $this->get("/r/escribir/{$this->key}?p=88")->assertNotFound();
    $this->post("/r/escribir/{$this->key}?p=88", ['t' => OpenReviewController::stamp($this->site, time() - 10), 'rating' => 5, 'author_name' => 'Ana'])->assertNotFound();
    expect($this->reviewsInWs(fn () => Review::query()->count()))->toBe(0);
});

it('el formulario del pedido y el NPS usan el color de la marca; sin color, el de siempre', function () {
    $request = $this->reviewsSentRequest();
    $path = $this->reviewsFormPath($request);
    $this->get($path)->assertOk()->assertSee('--accent: #2563eb', false)->assertDontSee('#FDE68A', false);
    $this->ws->forceFill(['brand_kit' => ['color' => '#FDE68A']])->save();
    // Un color claro lleva el texto oscuro encima.
    $this->get($path)->assertOk()->assertSee('--accent: #FDE68A', false)->assertSee('--accent-fg: #', false);
});

it('ajustes: guarda los interruptores de la ficha, renueva la caché y dice qué falta en el plugin y la IA', function () {
    Bus::fake([RefreshProductReviewSummariesJob::class]);
    $api = "/api/w/{$this->ws->publicId()}/reviews/settings";
    $get = $this->actingAs($this->owner)->getJson($api)->assertOk();
    expect($get->json('settings.storefront'))->toBe(['ai_summary' => true, 'write' => true])
        ->and($get->json('options.storefront'))->toHaveKeys(['plugin', 'ai_available', 'summaries', 'min_reviews'])
        ->and($get->json('options.storefront.plugin.version'))->toBe('0.1.12')
        ->and($get->json('options.storefront.min_reviews'))->toBe(3);

    $before = $this->getJson("/p/{$this->key}/reviews?product_id=88")->json('write_url');
    expect($before)->not->toBeNull();
    $settings = $get->json('settings');
    $settings['storefront'] = ['ai_summary' => true, 'write' => false];
    $this->actingAs($this->owner)->putJson($api, $settings)->assertOk()->assertJsonPath('settings.storefront.write', false);
    expect($this->getJson("/p/{$this->key}/reviews?product_id=88")->json('write_url'))->toBeNull();
    Bus::assertDispatched(RefreshProductReviewSummariesJob::class);

    // Sin `storefront` en la petición se queda lo guardado.
    unset($settings['storefront']);
    $this->actingAs($this->owner)->putJson($api, $settings)->assertOk()->assertJsonPath('settings.storefront', ['ai_summary' => true, 'write' => false]);
});
