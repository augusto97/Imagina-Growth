<?php

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Support\ReviewReplyDraft;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Reviews\Support\ReviewsFixtures;

/*
 * «Sugerir respuesta» a una reseña (0.56.0, función `review_reply`, modulos.md M15): la IA propone y una persona publica.
 * Sin cifras que no estén en la reseña, el producto o la tienda; sin promesas de devoluciones, descuentos ni regalos; de
 * 1 a 3 estrellas, disculpa y el WhatsApp de la tienda; hasta 600 caracteres. Nada se publica ni se guarda.
 */

uses(ReviewsFixtures::class);

beforeEach(function () {
    $this->reviewsSetUp();
    Http::fake();
    $this->api = "/api/w/{$this->ws->publicId()}/reviews";
    $this->mk = fn (array $a) => $this->reviewsInWs(fn () => Review::query()->create($a + [
        'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_product_id' => '88', 'source' => 'request',
        'status' => 'published', 'published_at' => now(), 'author_name' => 'Ana R.', 'verified_buyer' => true,
    ]));
    $this->ws->forceFill(['settings' => array_replace_recursive($this->ws->settings ?? [], [
        'business_profile' => ['name' => 'Pinturas La 14', 'whatsapp' => '+57 300 555 1234'],
        'brand_tone' => ['summary' => 'Cercano y directo, tutea.', 'updated_at' => now()->toIso8601String()],
    ])])->save();
});

it('propone la respuesta con la reseña, el producto, la tienda y el tono, sin datos del cliente', function () {
    $review = ($this->mk)(['rating' => 5, 'title' => 'Cubre bien', 'body' => 'Cubre en una mano. Mi correo es ana@ejemplo.com']);
    $ai = FakeAiGateway::install()->replyJson(['texto' => '¡Gracias, Ana! Qué bueno que la Pintura Azul te cubrió en una mano.']);

    $this->actingAs($this->owner)->postJson($this->api.'/'.$review->publicId().'/reply-draft')->assertOk()
        ->assertExactJson(['text' => '¡Gracias, Ana! Qué bueno que la Pintura Azul te cubrió en una mano.']);

    $request = $ai->requests[0]['request'];
    $sent = (string) $request->messages[0]['content'];
    expect($request->feature)->toBe(ReviewReplyDraft::FEATURE)
        ->and($sent)->toContain('Cubre en una mano')->toContain('Pintura Azul 1 galón')->toContain('Pinturas La 14')->toContain('"autor":"Ana"')
        ->not->toContain('ana@ejemplo.com')->not->toContain('Ana R.')
        ->and($request->system)->toContain('Cercano y directo')->toContain('nunca prometas devoluciones');
    // Nada se publicó ni se guardó.
    expect($review->fresh()->owner_reply)->toBeNull();
    Http::assertNothingSent();
});

it('de 1 a 3 estrellas pide disculpa y da el WhatsApp de la tienda', function () {
    $review = ($this->mk)(['rating' => 2, 'body' => 'Llegó con la tapa rota.']);
    $ai = FakeAiGateway::install()->replyJson(['texto' => 'Ana, lamentamos que llegara con la tapa rota. Escríbenos a https://wa.me/573005551234 y lo revisamos.']);

    $this->actingAs($this->owner)->postJson($this->api.'/'.$review->publicId().'/reply-draft')->assertOk()
        ->assertJsonPath('text', 'Ana, lamentamos que llegara con la tapa rota. Escríbenos a https://wa.me/573005551234 y lo revisamos.');
    $request = $ai->requests[0]['request'];
    expect($request->system)->toContain('discúlpate')->and((string) $request->messages[0]['content'])->toContain('https://wa.me/573005551234');
});

it('rechaza cifras inventadas, enlaces ajenos, promesas y textos largos: corrige una vez y si no, nada', function () {
    $review = ($this->mk)(['rating' => 1, 'body' => 'No me gustó el color.']);
    $draft = app(ReviewReplyDraft::class);
    $facts = ['1', 'No me gustó el color.', 'Pintura Azul 1 galón', 'Pinturas La 14', 'https://wa.me/573005551234'];
    expect($draft->problems('Te devolvemos tu dinero.', $facts))->not->toBe([])
        ->and($draft->problems('Te damos un 20% de descuento.', $facts))->not->toBe([])
        ->and($draft->problems('Te enviamos un regalo.', $facts))->not->toBe([])
        ->and($draft->problems('Mira https://otra.co', $facts))->not->toBe([])
        ->and($draft->problems(str_repeat('a', 601), $facts))->not->toBe([])
        ->and($draft->problems('Lamentamos que el color no te gustara. Escríbenos a https://wa.me/573005551234.', $facts))->toBe([]);

    $ai = FakeAiGateway::install()
        ->replyJson(['texto' => 'Lo sentimos. Te damos un cupón del 10% para tu próxima compra.'])
        ->replyJson(['texto' => 'Lamentamos que el color no te gustara. Escríbenos a https://wa.me/573005551234.']);
    $this->actingAs($this->owner)->postJson($this->api.'/'.$review->publicId().'/reply-draft')->assertOk()
        ->assertJsonPath('text', 'Lamentamos que el color no te gustara. Escríbenos a https://wa.me/573005551234.');
    expect($ai->requests)->toHaveCount(2);

    $ai->replyJson(['texto' => 'En 5 días te llega otro.'])->replyJson(['texto' => 'En 5 días te llega otro.']);
    $this->actingAs($this->owner)->postJson($this->api.'/'.$review->publicId().'/reply-draft')->assertUnprocessable();

    // Sin IA lo dice en palabras, nunca con el código del motivo (0.86.0).
    $ai->failWith('budget');
    $this->actingAs($this->owner)->postJson($this->api.'/'.$review->publicId().'/reply-draft')->assertStatus(503)
        ->assertExactJson(['message' => 'Se alcanzó el tope de gasto en IA de este mes. Puedes seguir a mano.', 'reason' => 'budget']);
    $ai->enabled = false;
    $this->actingAs($this->owner)->postJson($this->api.'/'.$review->publicId().'/reply-draft')->assertStatus(503)
        ->assertExactJson(['message' => 'La IA no está activa en este negocio. Escribe la respuesta a mano.', 'reason' => 'disabled']);
});

it('solo quien maneja marketing y usa la IA, y solo reseñas de su espacio de trabajo', function () {
    $review = ($this->mk)(['rating' => 4, 'body' => 'Buena.']);
    FakeAiGateway::install()->replyJson(['texto' => '¡Gracias!']);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->postJson($this->api.'/'.$review->publicId().'/reply-draft')->assertForbidden();

    // El dueño de otro espacio de trabajo no encuentra la reseña desde el suyo.
    $otherOwner = $this->userWith2fa();
    $other = $this->workspaceFor($otherOwner, 'Otra tienda');
    $this->actingAs($otherOwner)->postJson("/api/w/{$other->publicId()}/reviews/{$review->publicId()}/reply-draft")->assertNotFound();
    $this->actingAs($this->owner)->postJson($this->api.'/rv_'.str_repeat('0', 26).'/reply-draft')->assertNotFound();
});
