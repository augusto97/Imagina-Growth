<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Contracts\KnowledgeRetriever;
use App\Domain\Knowledge\Data\KnowledgeHit;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\CommentCase;
use App\Domain\Messaging\Comments\CommentCheck;
use App\Domain\Messaging\Comments\CommentStyle;
use App\Domain\Messaging\Comments\DecideComment;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Support\CommentProducts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\CommentFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * 0.86.0 «La IA en los comentarios, con su propia configuración» (docs/diseno/comentarios-ia.md §5 y §7): la IA responde con
 * la voz que eligió el negocio para las redes, sabe lo mismo que el agente del chat y el código decide qué sale.
 */

uses(MessagingFixtures::class, CommentFixtures::class);

beforeEach(function () {
    $this->setUpComments();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
});

/** La biblioteca con estos trozos, sin pasar por el índice. @param list<array{0: string, 1: string}> $hits */
function voiceLibrary(array $hits): void
{
    app()->instance(KnowledgeRetriever::class, new class($hits) implements KnowledgeRetriever
    {
        /** @param list<array{0: string, 1: string}> $hits */
        public function __construct(private readonly array $hits) {}

        public function search(string $workspaceId, string $query, int $limit = 4): array
        {
            if ($this->hits === []) {
                throw new RuntimeException('El buscador no responde');
            }

            return array_map(fn (array $h) => new KnowledgeHit(1, 'kns_1', $h[0], 'faq', null, $h[1], 1.0), $this->hits);
        }
    });
}

/** El plan de un comentario sin guardar nada. */
function voicePlan(object $test, string $comment, array $style = [], array $settings = [], string $network = 'facebook')
{
    return $test->inWs(fn () => app(DecideComment::class)->handle(new CommentCase($test->ws->id, $network, $comment, 'Llegó la silla Eames blanca para tu comedor',
        CommentStyle::normalize($style), CommentAi::normalize($settings + ['enabled' => true, 'public' => 'auto', 'private' => 'auto'], $network))));
}

/** Los privados que salieron. @return list<string> */
function voiceSent(object $test): array
{
    return array_values(array_map(fn (array $g) => (string) ($g['body']['message']['text'] ?? ''), array_filter($test->graph, fn (array $g) => str_ends_with($g['path'], '/messages'))));
}

it('un «¿precio?» da el precio del catálogo si así lo eligió; si invita, no lo dice en público y el privado sí', function () {
    [$site] = $this->connectedSite($this->ws);
    $this->catalogProduct($site, 'Silla Eames blanca', 239000);
    $this->catalogProduct($site, 'Silla de oficina', 480000);
    $this->catalogProduct($site, 'Mesa de comedor', 900000);
    $this->commentAi(['public' => 'auto', 'private' => 'auto']);

    $this->commentStyle(['actions' => ['price' => 'answer']]);
    $comment = $this->comment('¿Precio?');
    $this->ai->replyJson(['intencion' => 'price', 'publica' => '¡Hola! La silla Eames blanca está en $239.000 😊', 'privada' => '¡Hola! ¿La quieres?', 'fuente' => 'P1']);
    expect($this->answerComment($comment))->toBe('answered')->and($comment->refresh()->reply_body)->toBe('¡Hola! La silla Eames blanca está en $239.000 😊');
    // Sabe cuál es el producto de la publicación (y solo ese), con su precio ya escrito.
    [$system, $message] = $this->asked();
    expect($message)->toContain('[P1] Producto: Silla Eames blanca: $239.000. Disponible.')->not->toContain('oficina')->not->toContain('Mesa')
        ->and($system)->toContain('- Si pregunta el precio: responde con el dato si lo tienes; si no, dile que le escribiste por privado.');

    // «Invita»: el precio del catálogo no va en público. Se le pide corregirlo una vez.
    $this->commentStyle(['actions' => ['price' => 'invite']]);
    $comment = $this->comment('¿Precio?');
    $this->ai->replyJson(['intencion' => 'price', 'publica' => 'Está en $239.000', 'privada' => '¡Hola! Está en $239.000.', 'fuente' => 'P1'])
        ->replyJson(['intencion' => 'price', 'publica' => '¡Hola! Te escribimos por privado.', 'privada' => '¡Hola! Está en $239.000.', 'fuente' => 'P1']);
    expect($this->answerComment($comment))->toBe('answered')->and($comment->refresh()->reply_body)->toBe('¡Hola! Te escribimos por privado.')
        ->and(voiceSent($this))->toBe(['¡Hola! ¿La quieres?', '¡Hola! Está en $239.000.'])
        ->and($this->asked()[0])->toContain('- Si pregunta el precio: dile que le escribiste por privado, sin dar el dato en público.');
    $corrected = $this->ai->requests[2]['request']->messages;
    expect($corrected)->toHaveCount(3)->and($corrected[2]['content'])->toContain('`publica`: cifras que no estaban: $239.000')->not->toContain('`privada`');

    // Sin catálogo ni ficha no inventa: queda para el equipo.
    DB::table('products')->delete();
    $comment = $this->comment('¿Precio?');
    $this->ai->replyJson(['intencion' => 'price', 'publica' => 'Desde $200.000', 'privada' => ''])->replyJson(['intencion' => 'price', 'publica' => 'Desde $200.000', 'privada' => '']);
    expect($this->answerComment($comment))->toBe('team')->and($comment->refresh()->ai_reason)->toBe('numbers')->and($comment->ai_public_draft)->toBeNull();
});

it('un tema que el negocio no trata en público nunca sale solo: queda para el equipo con el tema y la propuesta', function () {
    $this->commentAi(['public' => 'auto', 'private' => 'auto']);
    $this->commentStyle(['topics' => ['Política o religión', 'La competencia']]);
    $comment = $this->comment('¿Son mejores que la tienda de al lado?');
    // La IA puede escribir el tema distinto: se toma el más parecido, nunca se deja pasar.
    $this->ai->replyJson(['intencion' => 'info', 'tema' => 'la Competencia', 'publica' => '¡Hola! Escríbenos por privado y te ayudamos.', 'privada' => '¡Hola! ¿Qué buscas?']);

    expect($this->answerComment($comment))->toBe('team')->and($this->graph)->toBe([]);
    $comment->refresh();
    expect($comment->ai_reason)->toBe('topic')->and($comment->ai_topic)->toBe('La competencia')->and($comment->status)->toBe(SocialComment::OPEN)
        ->and($comment->ai_public_draft)->toBe('¡Hola! Escríbenos por privado y te ayudamos.')->and($comment->ai_private_draft)->toBe('¡Hola! ¿Qué buscas?')
        ->and((string) DB::table('social_comments')->where('id', $comment->id)->value('ai_topic'))->not->toContain('competencia');
    $request = end($this->ai->requests)['request'];
    expect($request->system)->toContain("- Política o religión\n- La competencia")
        ->and($request->outputSchema['properties']['tema']['enum'])->toBe(['ninguno', 'Política o religión', 'La competencia']);
    $row = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/comments?status=review")->json('data'))->firstWhere('id', $comment->publicId());
    expect($row['ai'])->toMatchArray(['status' => 'team', 'reason' => 'topic', 'topic' => 'La competencia']);

    // Si prefiere invitar, responde sola, pero sin dar datos de lo que sabe.
    AgentSettings::query()->withoutGlobalScopes()->create(['workspace_id' => $this->ws->id, 'profile' => ['shipping' => 'Envío gratis desde $150.000.']]);
    $style = ['topics' => ['La competencia'], 'topic_action' => 'invite'];
    $this->ai->replyJson(['intencion' => 'info', 'tema' => 'La competencia', 'publica' => 'Nosotros damos envío gratis desde $150.000', 'privada' => ''])
        ->replyJson(['intencion' => 'info', 'tema' => 'La competencia', 'publica' => '¡Hola! Escríbenos por privado.', 'privada' => '']);
    $plan = voicePlan($this, '¿Son mejores que la tienda de al lado?', $style);
    expect($plan->status)->toBe('answered')->and($plan->topic)->toBe('La competencia')->and($plan->public)->toBe('¡Hola! Escríbenos por privado.');

    // Sin temas, ni se le pregunta.
    $this->ai->replyJson(['intencion' => 'info', 'publica' => 'Hola', 'privada' => '']);
    voicePlan($this, 'Hola');
    expect(end($this->ai->requests)['request']->outputSchema['properties'])->not->toHaveKey('tema')->and($this->asked()[0])->not->toContain('# Temas');
});

it('una palabra prohibida no sale nunca, ni en público ni por privado', function () {
    $style = ['banned' => ['barato', 'a la orden', '🙏']];
    $this->ai->replyJson(['intencion' => 'praise', 'publica' => '¡Gracias! Somos los más baratos', 'privada' => ''])
        ->replyJson(['intencion' => 'praise', 'publica' => '¡Gracias por escribir!', 'privada' => '']);
    expect(voicePlan($this, 'Me encanta', $style)->public)->toBe('¡Gracias por escribir!')
        ->and($this->asked()[0])->toContain('No uses nunca estas palabras ni sus variantes: barato, a la orden, 🙏.')
        ->and(end($this->ai->requests)['request']->messages[2]['content'])->toContain('palabras que el negocio no quiere: barato');

    $this->ai->replyJson(['intencion' => 'price', 'publica' => 'Te escribimos', 'privada' => 'Hola, a la órden'])->replyJson(['intencion' => 'price', 'publica' => 'Gracias 🙏🏽', 'privada' => 'Hola']);
    $plan = voicePlan($this, '¿Precio?', $style);
    expect($plan->status)->toBe('team')->and($plan->reason)->toBe('words')->and($plan->public)->toBeNull()->and($plan->private)->toBeNull();

    // Por palabra completa: «baratillo» no es «barato».
    expect(CommentCheck::bannedIn('Pasa al baratillo, ¡A LA ORDEN!', ['barato', 'a la orden']))->toBe(['a la orden'])
        ->and(CommentCheck::bannedIn('Con todo el ❤️', ['❤']))->toBe(['❤']);
});

it('no publica una respuesta más larga de lo que eligió, contando la firma', function () {
    $long = trim(str_repeat('Gracias por escribir. ', 15)); // 329 letras
    $this->ai->replyJson(['intencion' => 'praise', 'publica' => $long, 'privada' => ''])->replyJson(['intencion' => 'praise', 'publica' => $long, 'privada' => '']);
    expect(voicePlan($this, 'Lindo', ['length' => 'one'])->reason)->toBe('long')->and($this->asked()[0])->toContain('una sola frase');

    $this->ai->replyJson(['intencion' => 'praise', 'publica' => $long, 'privada' => '']);
    expect(voicePlan($this, 'Lindo', ['length' => 'short'])->status)->toBe('answered');

    $case = fn (array $style) => new CommentCase($this->ws->id, 'facebook', 'Hola', '', CommentStyle::normalize($style), CommentAi::normalize([]));
    expect($case(['length' => 'long'])->publicMax())->toBe(1000)->and($case(['length' => 'long', 'signature' => 'Café Uno'])->publicMax())->toBe(991);
});

it('la firma la pone el código al final de la respuesta pública, una sola vez y nunca por privado', function () {
    $style = ['signature' => '— Equipo de la tienda'];
    $this->ai->replyJson(['intencion' => 'price', 'publica' => '¡Hola! Te escribimos por privado.', 'privada' => '¡Hola! ¿Cuál buscas?']);
    $plan = voicePlan($this, '¿Precio?', $style);
    expect($plan->public)->toBe("¡Hola! Te escribimos por privado.\n— Equipo de la tienda")->and($plan->private)->toBe('¡Hola! ¿Cuál buscas?')
        ->and($this->asked()[0])->toContain('No firmes');

    $this->ai->replyJson(['intencion' => 'praise', 'publica' => '¡Gracias! — equipo de la tienda', 'privada' => '']);
    expect(voicePlan($this, 'Lindo', $style)->public)->toBe("¡Gracias!\n— Equipo de la tienda");
});

it('cada clase de comentario hace lo que eligió el negocio: no responde, se lo deja al equipo o contesta', function () {
    $style = ['actions' => ['price' => 'none', 'buy' => 'team', 'praise' => 'none', 'other' => 'team']];
    // «No responde» solo calla en público: el privado sale si la cuenta lo tiene.
    $this->ai->replyJson(['intencion' => 'price', 'publica' => 'No debería salir', 'privada' => '¡Hola! ¿Cuál buscas?']);
    $plan = voicePlan($this, '¿Precio?', $style);
    expect($plan->status)->toBe('answered')->and($plan->public)->toBeNull()->and($plan->sendPrivate)->toBeTrue()
        ->and($this->asked()[0])->toContain('- Si pregunta el precio: déjala vacía.');

    $this->ai->replyJson(['intencion' => 'buy', 'publica' => '¡Claro! Te escribimos.', 'privada' => '¡Hola! ¿Cuántas quieres?']);
    $plan = voicePlan($this, 'Quiero una', $style);
    expect([$plan->status, $plan->reason, $plan->sendPublic, $plan->sendPrivate])->toBe(['team', 'chosen', false, false])
        ->and($plan->public)->toBe('¡Claro! Te escribimos.')->and($plan->private)->toBe('¡Hola! ¿Cuántas quieres?');

    $this->ai->replyJson(['intencion' => 'praise', 'publica' => '¡Gracias!', 'privada' => '']);
    expect(voicePlan($this, 'Lindo', $style))->status->toBe('skipped')->reason->toBe('nothing');

    // En una cuenta donde la IA solo oculta el spam, lo del equipo no molesta a nadie.
    $this->ai->replyJson(['intencion' => 'other', 'publica' => '', 'privada' => '']);
    expect(voicePlan($this, 'Hola a todos', $style, ['public' => 'off', 'private' => 'off', 'hide_spam' => true]))->status->toBe('skipped')->reason->toBe('nothing');

    // Una queja siempre va al equipo.
    $this->ai->replyJson(['intencion' => 'complaint', 'publica' => 'Lamentamos lo ocurrido.', 'privada' => 'No debería quedar']);
    expect(voicePlan($this, 'Llegó roto', $style))->reason->toBe('complaint')->private->toBeNull()->sendPublic->toBeFalse();
});

it('habla en redes como eligió el negocio, en LinkedIn más formal, y por privado como en el chat', function () {
    AgentSettings::query()->withoutGlobalScopes()->create(['workspace_id' => $this->ws->id, 'personality' => ['style' => 'cheerful', 'address' => 'usted', 'emojis' => 'none']]);
    $style = ['tone' => 'direct', 'address' => 'tu', 'length' => 'long', 'emojis' => 'some', 'examples' => [['comment' => '¿Dónde quedan?', 'reply' => '¡En el centro! Te esperamos 💛 Hoy la silla está a $99.000']]];
    $ask = function (string $network, array $over = []) use ($style): string {
        $this->ai->replyJson(['intencion' => 'other', 'publica' => 'Hola', 'privada' => '']);
        voicePlan($this, 'Hola', $over + $style, [], $network);

        return $this->asked()[0];
    };
    $system = $ask('instagram');
    expect($system)->toContain('en Instagram')->toContain('Tono directo y concreto, sin rodeos ni relleno; tutea; hasta 4 frases cortas; puedes usar uno o dos emojis')
        ->toContain('Habla como en el chat del negocio: alegre, entusiasta y positivo, sin exagerar, en español neutro, tratando a la persona de usted (nunca la tutees). Sin emojis.')
        ->toContain("Comentario: «¿Dónde quedan?»\nRespuesta: «¡En el centro! Te esperamos 💛 Hoy la silla está a \$99.000»")->toContain('no digas que eres una persona')
        ->not->toContain('datos tapados')->and($ask('instagram', ['examples' => [['comment' => 'Hola', 'reply' => 'Escríbenos al [teléfono]']]]))->toContain('[teléfono] son datos tapados: no los escribas');
    expect($ask('linkedin'))->toContain('Tono cordial y profesional; tutea')->toContain('por mensaje a la página')->toContain('Deja `privada` vacía')
        ->and($ask('linkedin', ['linkedin_formal' => false]))->toContain('Tono directo y concreto')
        ->and($ask('facebook', ['address' => 'auto', 'length' => 'short', 'emojis' => 'few', 'tone' => 'warm']))
        ->toContain('Tono cercano, cálido y claro; con el trato que use la persona (tú o usted); corta: 1 o 2 frases; como mucho un emoji.');

    // Un ejemplo enseña el estilo: su precio no respalda nada.
    $wrong = ['intencion' => 'info', 'publica' => 'Hoy la silla está a $99.000', 'privada' => ''];
    $this->ai->replyJson($wrong)->replyJson($wrong);
    expect(voicePlan($this, '¿Qué trae?', $style))->status->toBe('team')->reason->toBe('numbers');
});

it('sabe lo mismo que el agente: la ficha, la biblioteca y los productos, y dice de dónde salió el dato', function () {
    [$site] = $this->connectedSite($this->ws);
    $this->catalogProduct($site, 'Silla Eames blanca', 239000, ['regular_price' => 280000, 'type' => 'variable', 'stock_status' => 'outofstock',
        'short_description' => 'Para comedor. Antes a $310.000.', 'specs' => 'Material: madera']);
    AgentSettings::query()->withoutGlobalScopes()->create(['workspace_id' => $this->ws->id, 'profile' => ['about' => 'Muebles para la casa.', 'shipping' => 'Envío gratis desde $150.000 a todo el país.']]);
    voiceLibrary([['Armado', 'El armado cuesta $30.000.']]);

    $this->ai->replyJson(['intencion' => 'availability', 'publica' => 'Enviamos gratis desde $150.000 y el armado cuesta $30.000 [B1].', 'privada' => '', 'fuente' => 'f2, B1, F9']);
    $plan = voicePlan($this, '¿Hacen envíos y armado?');
    expect($plan->public)->toBe('Enviamos gratis desde $150.000 y el armado cuesta $30.000.')
        ->and($plan->sources)->toBe([['kind' => 'profile', 'name' => 'Envíos y cobertura'], ['kind' => 'library', 'name' => 'Armado']]);
    [$system, $message] = $this->asked();
    expect($system)->toContain("[F1] Qué hace el negocio:\nMuebles para la casa.")->toContain("[F2] Envíos y cobertura:\nEnvío gratis desde \$150.000 a todo el país.")
        ->and($message)->toContain('[B1] Armado: El armado cuesta $30.000.')
        // Un precio viejo de la descripción no se le muestra: no sirve de respaldo.
        ->toContain('[P1] Producto: Silla Eames blanca: desde $239.000 (antes $280.000). Agotado. Para comedor. Antes a. Material: madera. https://tienda.co/p/silla-eames-blanca')
        ->not->toContain('310.000');

    // Un buscador que falla no frena la respuesta.
    voiceLibrary([]);
    $this->ai->replyJson(['intencion' => 'availability', 'publica' => 'Sí, enviamos a todo el país.', 'privada' => '', 'fuente' => '']);
    expect(voicePlan($this, '¿Hacen envíos?'))->status->toBe('answered')->sources->toBe([]);

    // Apagado, solo la publicación y las indicaciones, como antes.
    voiceLibrary([['Armado', 'El armado cuesta $30.000.']]);
    $wrong = ['intencion' => 'availability', 'publica' => 'Gratis desde $150.000', 'privada' => ''];
    $this->ai->replyJson($wrong)->replyJson($wrong);
    expect(voicePlan($this, '¿Hacen envíos?', ['use_knowledge' => false]))->reason->toBe('numbers')
        ->and(implode($this->asked()))->not->toContain('Armado')->not->toContain('Muebles para la casa')->not->toContain('Producto:');
});

it('puede dar el teléfono que el negocio puso en sus indicaciones, pero nunca publica un dato tapado', function () {
    $settings = ['instructions' => 'Invita a escribir al 300 123 4567.'];
    $this->ai->replyJson(['intencion' => 'info', 'publica' => '¡Hola! Escríbenos al 300 123 4567.', 'privada' => '', 'fuente' => 'IND']);
    expect(voicePlan($this, '¿Más info?', settings: $settings))->public->toBe('¡Hola! Escríbenos al 300 123 4567.')->sources->toBe([['kind' => 'instructions', 'name' => null]]);

    $masked = ['intencion' => 'info', 'publica' => 'Llámanos al [teléfono]', 'privada' => ''];
    $this->ai->replyJson($masked)->replyJson($masked);
    expect(voicePlan($this, 'Mi correo es ana@ejemplo.com, ¿me escriben?'))->reason->toBe('numbers')->and($this->asked()[1])->toContain('[correo]')->not->toContain('ana@ejemplo.com');
});

it('encuentra el producto del que hablan por la palabra que pocos tienen, también en plural y sin tildes', function () {
    [$site] = $this->connectedSite($this->ws);
    foreach (['Vinilo blanco galón' => 90000, 'Vinilo terracota galón' => 95000, 'Vinilo azul galón' => 91000, 'Brocha de cerda' => 12000] as $name => $price) {
        $this->catalogProduct($site, $name, $price);
    }
    $this->catalogProduct($site, 'Vinilo terracota oculto', 1000, ['status' => 'draft']);
    $find = fn (string $comment, string $post = '') => array_column($this->inWs(fn () => app(CommentProducts::class)->find($this->ws->id, $comment, $post)), 'name');

    expect($find('¿Precio?', '¡Llegó el color del año! Vinilo TERRACOTA en galón, perfecto para tu sala 🎨'))->toBe(['Vinilo terracota galón'])
        // Lo que nombra quien comenta pesa más que la publicación.
        ->and($find('¿Y el azul cuánto vale?', 'Vinilo terracota en galón'))->toBe(['Vinilo azul galón'])
        ->and($find('¿Tienen brochas?'))->toBe(['Brocha de cerda'])->and($find('😍 hola, info', ''))->toBe([]);
    DB::table('products')->update(['deleted_at' => now()]);
    expect($find('¿Tienen brochas?'))->toBe([]);
});

it('el borrador habla igual, con la misma firma y las mismas reglas, y siempre propone algo', function () {
    AgentSettings::query()->withoutGlobalScopes()->create(['workspace_id' => $this->ws->id, 'profile' => ['hours' => 'Abrimos de 9 a. m. a 6 p. m.']]);
    $this->commentStyle(['tone' => 'cheerful', 'signature' => '— Tu tienda', 'banned' => ['tranqui'], 'actions' => ['availability' => 'none']]);
    $this->commentAi(['public' => 'auto', 'instructions' => 'Di que hay parqueadero.']);
    $comment = $this->comment('¿A qué hora abren?');
    $url = "/api/w/{$this->ws->publicId()}/inbox/comments/{$comment->publicId()}/draft";
    $this->ai->replyJson(['texto' => 'Tranqui, abrimos a las 9 a. m.'])->replyJson(['texto' => '¡Hola! Abrimos a las 9 a. m. 🎉']);

    $this->actingAs($this->owner)->postJson($url, ['mode' => 'public'])->assertOk()->assertJsonPath('text', "¡Hola! Abrimos a las 9 a. m. 🎉\n— Tu tienda");
    [$system, $message] = $this->asked();
    expect($system)->toContain('Tono alegre')->toContain('Abrimos de 9 a. m. a 6 p. m.')->not->toContain('déjala vacía')
        ->toContain('- Si pregunta si hay, por envíos, el horario o dónde queda: responde con el dato si lo tienes')->and($message)->toContain('Di que hay parqueadero.');

    // Sin servicio, el motivo en palabras y no un código.
    $this->ai->failWith('budget');
    $this->actingAs($this->owner)->postJson($url, ['mode' => 'public'])->assertStatus(503)->assertJsonPath('reason', 'budget')
        ->assertJsonPath('message', 'Se alcanzó el tope de gasto en IA de este mes. Puedes seguir a mano.');
});
