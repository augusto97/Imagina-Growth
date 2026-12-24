<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\CommentStyle;
use App\Domain\Messaging\Comments\Models\CommentAiStyle;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Messaging\Support\CommentFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * 0.86.0 «La IA en los comentarios», su página (docs/diseno/comentarios-ia.md §3 y §6): cómo habla en redes y qué hace en cada
 * cuenta se ven y se guardan juntos, «Pruébala» decide con la misma función que un comentario de verdad y una respuesta del
 * equipo sirve de ejemplo.
 */

uses(MessagingFixtures::class, CommentFixtures::class);

beforeEach(function () {
    $this->setUpComments();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->url = "/api/w/{$this->ws->publicId()}/inbox/comments/ai";
});

/** Lo que manda la página al guardar: todo lo que tiene en pantalla, con lo que se cambió. */
function capSave(object $test, array $style = [], array $accounts = [], ?array $page = null): TestResponse
{
    $page ??= $test->actingAs($test->owner)->getJson($test->url)->assertOk()->json('data');

    return $test->actingAs($test->owner)->putJson($test->url, [
        'version' => $page['version'], 'style' => $style + $page['style'],
        'accounts' => array_map(fn (array $a) => ($accounts[$a['id']] ?? []) + $a['settings'] + ['id' => $a['id']], $page['accounts']),
    ]);
}

it('muestra cómo habla la IA, lo que sabe del negocio y cada cuenta con lo que hace; quien no administra no puede cambiarlo', function () {
    [$site] = $this->connectedSite($this->ws);
    $this->catalogProduct($site, 'Silla', 100000);
    $this->catalogProduct($site, 'Silla oculta', 100000, ['status' => 'draft']);
    $this->inWs(function () {
        AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'profile' => ['about' => 'Muebles.', 'shipping' => 'A todo el país.', 'returns' => 'Cinco días.']]);
        foreach ([['faq', 'ready'], ['faq', 'ready'], ['web', 'ready'], ['file', 'failed']] as $i => [$kind, $status]) {
            KnowledgeSource::query()->create(['workspace_id' => $this->ws->id, 'kind' => $kind, 'title' => "Fuente {$i}", 'status' => $status, 'content_hash' => "h{$i}"]);
        }
    });
    $this->commentAi(['public' => 'auto', 'private' => 'review', 'hide_spam' => true]);
    $this->comment('Hola', ['ai_status' => 'answered', 'reply_by_ai' => true, 'private_by_ai' => true, 'ai_at' => now()]);
    $this->comment('Hola', ['ai_status' => 'review', 'ai_public_draft' => 'Hola', 'ai_at' => now()]);
    $this->comment('Hola', ['ai_status' => 'hidden', 'ai_at' => now()->subDays(40)]);

    $data = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('data');
    expect($data['style'])->toBe(CommentStyle::normalize([]))->and($data['defaults'])->toBe($data['style'])->and($data['can_edit'])->toBeTrue()
        ->and($data['knowledge'])->toBe(['profile' => 33, 'faqs' => 2, 'documents' => 1, 'products' => 1])
        ->and($data['limits'])->toMatchArray(['signature' => 30, 'topics' => 10, 'topic' => 60, 'banned' => 20, 'banned_word' => 30, 'examples' => 12,
            'example_comment' => 300, 'example_reply' => 500, 'instructions' => 1000, 'keywords' => 10, 'per_hour' => 60])
        ->and($data['ai_unavailable'])->toBeNull()
        // El número de WhatsApp no responde comentarios.
        ->and(array_column($data['accounts'], 'network'))->toBe(['facebook', 'instagram', 'linkedin']);
    [$page, , $linkedin] = $data['accounts'];
    expect($page)->toMatchArray(['id' => $this->facebook->publicId(), 'name' => 'La Montaña', 'active' => true, 'supports' => ['private' => true, 'hide' => true],
        'stats' => ['days' => 30, 'public' => 1, 'private' => 1, 'review' => 1, 'team' => 0, 'hidden' => 0]])
        ->and($page['settings'])->toMatchArray(['enabled' => true, 'public' => 'auto', 'private' => 'review', 'hide_spam' => true])
        ->and($linkedin['supports'])->toBe(['private' => false, 'hide' => false])->and($linkedin['settings']['enabled'])->toBeFalse();

    // Quien atiende la bandeja la ve, pero no la cambia.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $seen = $this->actingAs($agent)->getJson($this->url)->assertOk()->json('data');
    expect($seen['can_edit'])->toBeFalse()->and($seen['style'])->toBe($data['style']);
    $this->actingAs($agent)->putJson($this->url, ['version' => $data['version'], 'style' => $data['style'], 'accounts' => []])->assertForbidden();
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Viewer, true))->getJson($this->url)->assertForbidden();
});

it('guarda la voz y las cuentas en una sola petición, solo lo que cambió, y el registro no lleva los textos', function () {
    $saved = capSave($this, ['tone' => 'professional', 'signature' => '— Tu tienda', 'topics' => ['  La   competencia ', 'la competencia'], 'examples' => [['comment' => '¿Dónde quedan?', 'reply' => 'En el centro.']]],
        [$this->facebook->publicId() => ['enabled' => true, 'public' => 'auto', 'instructions' => 'Di que hay parqueadero.']])->assertOk()->json('data');
    expect($saved['style'])->toMatchArray(['tone' => 'professional', 'signature' => '— Tu tienda', 'topics' => ['La competencia'], 'address' => 'auto'])
        ->and($saved['style']['examples'][0])->toMatchArray(['comment' => '¿Dónde quedan?', 'reply' => 'En el centro.'])
        ->and($saved['accounts'][0]['settings'])->toMatchArray(['enabled' => true, 'public' => 'auto', 'instructions' => 'Di que hay parqueadero.'])
        ->and($saved['subscription_errors'])->toBe([])
        ->and($this->inWs(fn () => CommentStyle::of($this->ws->id)))->toBe($saved['style'])
        ->and((string) DB::table('comment_ai_styles')->value('settings'))->not->toContain('centro')
        // Encenderla en una página le pide a Meta sus comentarios; las cuentas que no cambiaron, ni se tocan.
        ->and(array_column($this->graph, 'path'))->each->toEndWith('/subscribed_apps')
        ->and(DB::table('audit_logs')->where('action', 'channel.comment_ai_saved')->count())->toBe(1);
    $audit = DB::table('audit_logs')->where('action', 'comments.style_saved')->sole();
    expect(json_decode((string) $audit->changes, true))->toBe(['fields' => ['comment_voice', 'comment_topics', 'comment_examples']]);
    $entry = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/audit-logs")->json('data'))->firstWhere('action', 'comments.style_saved');
    expect(json_encode($entry, JSON_UNESCAPED_UNICODE))->toContain('Cómo habla en redes')->toContain('Temas que no trata en público')->not->toContain('competencia');

    // Guardar sin cambios no escribe, no audita ni llama a Meta.
    $calls = count($this->graph);
    capSave($this)->assertOk()->assertJsonPath('data.version', $saved['version']);
    expect(count($this->graph))->toBe($calls)->and(DB::table('audit_logs')->whereIn('action', ['comments.style_saved', 'channel.comment_ai_saved'])->count())->toBe(2);

    // Si Meta no deja suscribir la página, se guarda y se dice.
    $this->graphError = true;
    $saved = capSave($this, [], [$this->facebook->publicId() => ['public' => 'review']])->assertOk()->json('data');
    expect($saved['accounts'][0]['settings']['public'])->toBe('review')->and($saved['subscription_errors'][$this->facebook->publicId()])->toBeString()->not->toBe('');
});

it('no pisa lo que guardó otra persona mientras tanto', function () {
    $before = $this->actingAs($this->owner)->getJson($this->url)->json('data');
    capSave($this, ['tone' => 'cheerful'])->assertOk();

    $conflict = capSave($this, ['tone' => 'direct'], [], $before)->assertStatus(409)->assertJsonPath('error', 'comments_ai_conflict');
    expect($conflict->json('data.style.tone'))->toBe('cheerful')->and($this->inWs(fn () => CommentStyle::of($this->ws->id))['tone'])->toBe('cheerful');
    capSave($this, ['tone' => 'direct'], [], $conflict->json('data'))->assertOk();

    // También si lo que cambió fue una cuenta (con el panel de antes, por ejemplo).
    $before = $this->actingAs($this->owner)->getJson($this->url)->json('data');
    $this->commentAi(['public' => 'auto'], $this->instagram);
    capSave($this, ['tone' => 'warm'], [], $before)->assertStatus(409);
    // Una cuenta que se desconectó ya no está en lo de ahora.
    $before = $this->actingAs($this->owner)->getJson($this->url)->json('data');
    $this->linkedin->forceFill(['status' => 'disconnected'])->save();
    expect(capSave($this, [], [], $before)->assertStatus(409)->json('data.accounts'))->toHaveCount(2);
});

it('si otra persona está guardando justo ahora, lo dice en palabras y no guarda nada', function () {
    $before = $this->actingAs($this->owner)->getJson($this->url)->json('data');
    $answered = $this->comment('¿Abren el domingo?', ['reply_body' => 'Sí, con gusto.', 'replied_at' => now()]);
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::lock(RedisKey::for($this->ws->id, 'comments:ai'), 600);
    expect($lock->get())->toBeTrue();
    try {
        $save = capSave($this, ['tone' => 'direct'], [], $before)->assertStatus(409)->assertJsonPath('error', 'busy');
        $example = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/inbox/comments/{$answered->publicId()}/example")->assertStatus(409);
    } finally {
        $lock->release();
        Sleep::fake(false);
    }
    expect($save->json('message'))->toContain('Otra persona está guardando')->and($example->json('message'))->toBe($save->json('message'))
        ->and(CommentAiStyle::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('valida lo que llega y no guarda nada a medias', function () {
    $facebook = $this->facebook->publicId();
    capSave($this, ['tone' => 'grosero'])->assertUnprocessable()->assertJsonValidationErrors('style.tone');
    capSave($this, ['signature' => str_repeat('a', 31)])->assertUnprocessable()->assertJsonValidationErrors('style.signature');
    capSave($this, ['actions' => ['praise' => 'invite']])->assertUnprocessable()->assertJsonValidationErrors('style.actions.praise');
    capSave($this, ['examples' => array_fill(0, 13, ['comment' => 'a', 'reply' => 'b'])])->assertUnprocessable()->assertJsonValidationErrors('style.examples');
    capSave($this, ['examples' => [['comment' => 'a', 'reply' => '']]])->assertUnprocessable()->assertJsonValidationErrors('style.examples.0.reply');
    $error = capSave($this, ['tone' => 'direct'], [$facebook => ['enabled' => true]])->assertUnprocessable()->assertJsonValidationErrors('accounts.0.public');
    expect($error->json('message'))->toContain('Elige qué hace la IA')->and(CommentAiStyle::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('avisa si un ejemplo trae una cifra o un enlace que el negocio no tiene, y no por los que sí', function () {
    [$site] = $this->connectedSite($this->ws);
    $this->catalogProduct($site, 'Silla', 239000);
    $this->inWs(function () {
        AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'profile' => ['shipping' => 'Gratis desde $150.000.']]);
        $source = KnowledgeSource::query()->create(['workspace_id' => $this->ws->id, 'kind' => 'faq', 'title' => 'Armado', 'status' => 'ready', 'content_hash' => 'h']);
        $source->chunks()->create(['workspace_id' => $this->ws->id, 'position' => 0, 'text' => 'El armado cuesta $30.000.', 'search_text' => 'armado cuesta']);
    });
    $reply = fn (string $text) => ['comment' => '¿Qué valor tiene?', 'reply' => $text];
    $saved = capSave($this, ['examples' => [$reply('Gratis desde $150.000 😊'), $reply('La silla está a $239.000 y el armado, $30.000'), $reply('Hoy a $99.000 en https://promo.example'), $reply('¡Gracias!')]])->json('data');
    $unknown = $saved['examples_unknown'];
    expect($unknown)->toHaveCount(1)->and($unknown[$saved['style']['examples'][2]['id']])->toBe(['$99.000', 'https://promo.example']);

    // Apagado lo que sabe el agente, solo valen las indicaciones de las cuentas.
    $this->commentAi(['public' => 'auto', 'instructions' => 'El armado cuesta $30.000.']);
    expect(capSave($this, ['use_knowledge' => false])->json('data.examples_unknown'))->toHaveCount(3);
});

it('«Pruébala» decide igual que con un comentario de verdad, sin guardar ni mandar nada', function (array $answers, string $comment, string $status, ?string $reason) {
    $style = ['topics' => ['La competencia'], 'banned' => ['barato'], 'signature' => '— Tu tienda', 'actions' => ['buy' => 'team', 'other' => 'none']];
    $settings = ['public' => 'auto', 'private' => 'auto', 'private_scope' => 'some', 'private_intents' => ['price'], 'hide_spam' => true];
    foreach ($answers as $answer) {
        $this->ai->replyJson($answer);
    }
    $tried = $this->actingAs($this->owner)->postJson($this->url.'/try', [
        'style' => CommentStyle::normalize($style), 'network' => 'facebook', 'account' => CommentAi::normalize($settings + ['enabled' => true]),
        'comment' => $comment, 'post' => 'Llegó la silla Eames blanca para tu comedor',
    ])->assertOk()->json('data');
    expect($this->graph)->toBe([])->and(DB::table('social_comments')->count())->toBe(0)->and(CommentAiStyle::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'like', 'comments.%')->count())->toBe(0);

    $this->commentStyle($style);
    $this->commentAi($settings);
    foreach ($answers as $answer) {
        $this->ai->replyJson($answer);
    }
    $row = $this->comment($comment);
    expect($this->answerComment($row))->toBe($status)->and($tried['outcome'])->toBe($status);
    $row->refresh();
    expect($tried['reason'])->toBe($row->ai_reason)->toBe($reason)->and($tried['intent'])->toBe($row->ai_intent)->and($tried['topic'])->toBe($row->ai_topic)
        ->and($tried['public'])->toBe($row->reply_body ?? $row->ai_public_draft)
        ->and($tried['sends']['public'])->toBe($row->reply_body !== null)->and($tried['sends']['private'])->toBe($row->private_replied_at !== null)
        ->and($tried['private'] !== null)->toBe($row->private_replied_at !== null || $row->ai_private_draft !== null);
    // Y se le pidió lo mismo a la IA.
    [$first, $last] = [$this->ai->requests[0]['request'], $this->ai->requests[count($answers)]['request']];
    expect($first->system)->toBe($last->system)->and($first->messages[0])->toBe($last->messages[0]);
})->with([
    'sale sola con el privado' => [[['intencion' => 'price', 'tema' => 'ninguno', 'publica' => '¡Hola! Te escribimos.', 'privada' => '¡Hola! ¿Cuál buscas?']], '¿Precio?', 'answered', null],
    'una queja' => [[['intencion' => 'complaint', 'tema' => 'ninguno', 'publica' => 'Lo sentimos.', 'privada' => '']], 'Llegó roto', 'team', 'complaint'],
    'un tema' => [[['intencion' => 'info', 'tema' => 'La competencia', 'publica' => 'Escríbenos.', 'privada' => '']], '¿Mejor que el de al lado?', 'team', 'topic'],
    'lo que deja al equipo' => [[['intencion' => 'buy', 'tema' => 'ninguno', 'publica' => 'Escríbenos.', 'privada' => '']], 'Quiero una', 'team', 'chosen'],
    'spam' => [[['intencion' => 'spam', 'tema' => 'ninguno', 'publica' => '', 'privada' => '']], 'Gana dinero', 'hidden', 'spam'],
    'no responde' => [[['intencion' => 'other', 'tema' => 'ninguno', 'publica' => '', 'privada' => '']], 'Jajaja', 'skipped', 'nothing'],
    'una palabra prohibida' => [array_fill(0, 2, ['intencion' => 'praise', 'tema' => 'ninguno', 'publica' => 'Muy barato', 'privada' => '']), 'Lindo', 'team', 'words'],
    'una cifra inventada' => [array_fill(0, 2, ['intencion' => 'price', 'tema' => 'ninguno', 'publica' => 'A $5.000', 'privada' => '']), '¿Precio?', 'team', 'numbers'],
]);

it('«Pruébala» supone la IA encendida si la cuenta la tiene apagada, y dice por qué si no hay IA', function () {
    $body = ['style' => CommentStyle::normalize([]), 'network' => 'instagram', 'comment' => '¿Precio?'];
    $this->ai->replyJson(['intencion' => 'price', 'publica' => '¡Hola! Te escribimos.', 'privada' => '¡Hola!']);
    $this->actingAs($this->owner)->postJson($this->url.'/try', $body)->assertOk()
        ->assertJsonPath('data.assumed', true)->assertJsonPath('data.outcome', 'answered')->assertJsonPath('data.sends', ['public' => true, 'private' => true]);

    // LinkedIn: solo en público. Una cuenta con lo suyo elegido, pero apagada, usa lo elegido.
    $this->ai->replyJson(['intencion' => 'price', 'publica' => 'Escríbanos.', 'privada' => 'No debería salir']);
    $this->actingAs($this->owner)->postJson($this->url.'/try', ['network' => 'linkedin', 'account' => CommentAi::normalize(['public' => 'review'], 'linkedin')] + $body)->assertOk()
        ->assertJsonPath('data.assumed', true)->assertJsonPath('data.outcome', 'review')->assertJsonPath('data.private', null);

    $this->actingAs($this->owner)->postJson($this->url.'/try', ['comment' => ' '] + $body)->assertUnprocessable()->assertJsonValidationErrors('comment');
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent, true))->postJson($this->url.'/try', $body)->assertForbidden();

    $asked = count($this->ai->requests);
    $this->ai->enabled = false;
    $this->actingAs($this->owner)->postJson($this->url.'/try', $body)->assertStatus(503)->assertJsonPath('reason', 'own_key')
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'La IA no está activa'));
    expect(count($this->ai->requests))->toBe($asked);
});

it('una respuesta del equipo sirve de ejemplo: sin datos personales ni firma, sin repetir y hasta doce', function () {
    $this->commentStyle(['signature' => '— Tu tienda']);
    $replied = fn (string $body, string $reply, array $more = []) => $this->comment($body, $more + ['author_name' => 'Luisa Gómez', 'reply_body' => $reply, 'replied_at' => now(),
        'replied_by' => $this->owner->id, 'status' => SocialComment::DONE]);
    $url = fn (SocialComment $c) => "/api/w/{$this->ws->publicId()}/inbox/comments/{$c->publicId()}/example";

    $comment = $replied('¿Envían a Cali? Mi correo es luisa@ejemplo.com', "¡Hola, Luisa! Sí, escríbenos al 300 123 4567.\n— Tu tienda");
    $this->actingAs($this->owner)->postJson($url($comment))->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.added', true);
    $example = $this->inWs(fn () => CommentStyle::of($this->ws->id))['examples'][0];
    expect($example['comment'])->toBe('¿Envían a Cali? Mi correo es [correo]')->and($example['reply'])->toBe('¡Hola! Sí, escríbenos al [teléfono].');
    $audit = DB::table('audit_logs')->where('action', 'comments.example_added')->sole();
    expect((string) $audit->changes)->not->toContain('Cali');
    // Otra vez el mismo no lo repite.
    $this->actingAs($this->owner)->postJson($url($comment))->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.added', false);

    // Solo lo que respondió una persona en público, y solo quien administra.
    foreach ([$this->comment('Hola'), $replied('Hola', 'Hola', ['replied_by' => null, 'reply_by_ai' => true])] as $other) {
        $this->actingAs($this->owner)->postJson($url($other))->assertUnprocessable();
    }
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent, true))->postJson($url($comment))->assertForbidden();

    $this->commentStyle(['examples' => array_map(fn (int $i) => ['comment' => "Pregunta {$i}", 'reply' => 'Sí'], range(1, 12))]);
    $full = $this->actingAs($this->owner)->postJson($url($comment))->assertUnprocessable();
    expect($full->json('message'))->toContain('12');
});
