<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Quality\Jobs\NameOldScores;
use App\Domain\Inbox\Quality\QualityRules;
use App\Domain\Inbox\Quality\ScorePeople;
use App\Domain\Intelligence\Ai\Agent\Actions\ScoreConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Intelligence\Ai\Agent\Queries\ConversationQuality;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Notices\Models\NoticePreference;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;
use Tests\Feature\Messaging\Support\MessagingFixtures;
use Tests\Support\TeamScores;

/*
 * «Métricas → Calidad» (0.88.0, docs/diseno/equipo-en-orden.md §7): la nota de cada chat queda a nombre de quien más escribió, con el
 * mensaje real que la explica; quien administra le deja un comentario y ella contesta; una nota puede dejar de contar o revisarse. Sirve
 * para ayudar: orden alfabético, sin puestos, el promedio desde cinco chats, y cada quien ve lo suyo solo si el dueño lo prende.
 */
uses(MessagingFixtures::class, TeamScores::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo($this->day());
    Str::createUlidsUsing(fn () => new Ulid(Ulid::generate(CarbonImmutable::now())));
    FakePushNotifier::install();
    $this->ai = FakeAiGateway::install();
    $this->owner->forceFill(['name' => 'Paola Ruiz'])->save();
    $this->inbox = "/api/w/{$this->ws->publicId()}/inbox";
    $this->api = "{$this->inbox}/quality";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->mateo = $this->teammate('Mateo Cano');
    $this->sofia = $this->teammate('Sofía Martínez');
});

afterEach(fn () => Str::createUlidsNormally());

/** La nota que deja `ScoreConversation` con lo que contesta la IA de mentira. */
function tqScored($test, $chat, array $reply): ?ConversationScore
{
    $test->travel(4)->hours();
    $test->ai->replyJson($reply + ['nota' => 4, 'motivo' => 'Le resolvió lo que preguntó', 'resolucion' => 'equipo', 'sentimiento' => 'positivo', 'tema' => 'Pedidos', 'mensaje' => 0]);

    return ($test->in)(fn () => app(ScoreConversation::class)->handle($test->ws, $chat->refresh()));
}

/** @return array<string, mixed> */
function tqOverview($test, $user = null, string $query = ''): array
{
    return $test->actingAs($user ?? $test->owner)->getJson($test->api.$query)->assertOk()->json('data');
}

it('deja la nota a nombre de quien más escribió en ese tramo y, si empatan, de quien escribió de último', function () {
    [$chat] = $this->talk([['in', 'Hola'], [$this->sofia, 'Hola, soy Sofía'], ['in', '¿Ya salió mi pedido?'], [$this->mateo, 'Déjame ver'], [$this->mateo, 'Sí, sale hoy']]);
    $first = tqScored($this, $chat, ['frase' => 5]);
    expect($first->user_id)->toBe($this->mateo->id)->and($first->people_at)->not->toBeNull();

    // El tramo siguiente se cuenta aparte: lo de antes no le suma a nadie.
    $this->say($chat, [['in', '¿Y a qué hora?'], [$this->mateo, 'En la tarde'], [$this->sofia, 'A las 3']]);
    expect(tqScored($this, $chat, ['frase' => 3])->user_id)->toBe($this->sofia->id);

    // Lo atendió solo la IA: no es de nadie, y ya se sabe.
    $this->say($chat, [['in', 'Gracias, ¿abren el sábado?'], ['ai', 'Sí, de 9 a 1'], ['auto', 'Gracias por escribirnos']]);
    $third = tqScored($this, $chat, ['frase' => 2, 'resolucion' => 'ia']);
    expect($third->user_id)->toBeNull()->and($third->people_at)->not->toBeNull();
});

it('si el chat salió mal por algo que no escribió una persona, la nota no se le carga a quien llegó a arreglarlo', function () {
    $lines = [['in', '¿Tienen la silla en azul?'], ['ai', 'Sí, vale 90.000'], ['in', '¡En la tienda dice 120.000!'], [$this->mateo, 'Tienes razón, ya lo corrijo'], [$this->mateo, 'Te la dejo en 90.000']];
    // La IA se equivocó y Mateo llegó después: con nota baja no es de nadie.
    [$chat, $said] = $this->talk($lines);
    expect($this->grade($chat, $said, 2, ['wrong' => 2])->user_id)->toBeNull();
    // Igual con uno automático, que nadie escribió.
    [$auto, $words] = $this->talk([['in', 'Tengo un reclamo'], ['auto', '¡Feliz día! Mira nuestras ofertas'], [$this->mateo, 'Ya te ayudo']]);
    expect($this->grade($auto, $words, 3, ['wrong' => 2])->user_id)->toBeNull();

    // Si quedó bien atendido, es de Mateo. Y si el que se torció fue él, también.
    [$good, $words] = $this->talk($lines);
    expect($this->grade($good, $words, 4, ['wrong' => 2])->user_id)->toBe($this->mateo->id);
    [$own, $words] = $this->talk($lines);
    expect($this->grade($own, $words, 1, ['wrong' => 4])->user_id)->toBe($this->mateo->id);
    // El reclamo del cliente no es un mensaje que alguien haya contestado mal.
    [$claim, $words] = $this->talk($lines);
    expect($this->grade($claim, $words, 2, ['wrong' => 3])->user_id)->toBe($this->mateo->id);
});

it('la frase es un mensaje real del chat: nunca algo que la IA no leyó, inventó o dijo otro asistente', function () {
    [$chat, $said] = $this->talk([['in', 'Hola'], ['other', 'Bienvenido a otra tienda'], [$this->mateo, 'Hola, ¿en qué te ayudo?']]);
    expect(tqScored($this, $chat, ['frase' => 3])->evidence_message_id)->toBe($said[2]->id);
    $schema = $this->ai->requests[0]['request']->outputSchema;
    expect($schema['properties']['frase'])->toBe(['type' => 'integer'])->and($schema['required'])->toContain('frase');

    foreach (['otro asistente' => 2, 'un número que no existe' => 9, 'ninguna' => 0, 'texto' => 'Hola, ¿en qué te ayudo?'] as $case => $phrase) {
        [$c] = $this->talk([['in', 'Hola'], ['other', 'Bienvenido a otra tienda'], [$this->mateo, 'Hola, ¿en qué te ayudo?']]);
        expect(tqScored($this, $c, ['frase' => $phrase])->evidence_message_id)->toBeNull($case);
    }

    // De un chat largo la IA lee lo último: no puede señalar lo que se recortó.
    config(['igr-ai.quality.transcript_chars' => 400]);
    [$long, $words] = $this->talk([['in', 'Lo primero que dijo'], [$this->mateo, str_repeat('Una respuesta larga. ', 15)], ['in', 'Listo, gracias'], [$this->mateo, 'Con gusto']]);
    $score = tqScored($this, $long, ['frase' => 1, 'mensaje' => 1]);
    expect(last($this->ai->requests)['request']->messages[0]['content'])->not->toContain('Lo primero que dijo')
        ->and($score->evidence_message_id)->toBeNull()->and($score->flagged_message_id)->toBeNull();
    expect($words)->toHaveCount(4);
});

it('muestra la frase tal como se dijo, sin datos personales, y no sale si el mensaje se borró', function () {
    [$chat, $said] = $this->talk([['in', 'Soy Clara, mi correo es clara@correo.co'], [$this->mateo, 'Listo Clara, te llamo al 3001234567 y te espero'], ['in', ['type' => 'image', 'text' => 'Así llegó']]], $this->mateo);
    $score = $this->grade($chat, $said, 5, ['phrase' => 2]);
    $quote = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/scores/{$score->publicId()}")->assertOk()->json('data.quote');
    expect($quote())->toBe(['id' => $said[1]->publicId(), 'who' => 'person', 'name' => 'Mateo Cano', 'text' => 'Listo [cliente], te llamo al [teléfono] y te espero', 'at' => $said[1]->created_at->toIso8601String()]);

    $score->forceFill(['evidence_message_id' => $said[0]->id])->save();
    expect($quote())->toMatchArray(['who' => 'customer', 'name' => null, 'text' => 'Soy [cliente], mi correo es [correo]']);
    // El archivo que el equipo borró, o el mensaje que el cliente eliminó, ya no explica nada.
    $score->forceFill(['evidence_message_id' => $said[2]->id])->save();
    expect($quote()['text'])->toBe('Foto: Así llegó');
    $said[2]->forceFill(['payload' => ['type' => 'image', 'text' => 'Así llegó', 'erased' => ['what' => 'image', 'reason' => 'mistake', 'by' => $this->owner->id, 'at' => now()->toIso8601String()]]])->save();
    expect($quote())->toBeNull();
    $score->forceFill(['evidence_message_id' => $said[0]->id])->save();
    $said[0]->forceFill(['payload' => ['type' => 'text', 'revoked' => true]])->save();
    expect($quote())->toBeNull();
});

it('les pone nombre a las notas de antes sin gastar IA, con la frase que ya se había señalado', function () {
    [$a, $said] = $this->talk([['in', 'Hola'], [$this->mateo, 'Hola'], [$this->mateo, 'No sé, mira la página']]);
    $old = $this->grade($a, $said, 2, ['wrong' => 3], old: true);
    [$b, $words] = $this->talk([['in', 'Hola'], ['ai', 'Hola']]);
    $ai = $this->grade($b, $words, 5, old: true);
    // Otro negocio, en la misma corrida.
    $other = $this->workspaceFor($this->userWith2fa());
    $elsewhere = $this->teammate('Otra persona', ws: $other);
    [$c, $theirs] = $this->talk([['in', 'Hola'], [$elsewhere, 'Hola']], ws: $other);
    $far = $this->grade($c, $theirs, 4, old: true);
    expect($old->people_at)->toBeNull();

    $this->artisan('igr:quality:people --limit=2')->assertSuccessful();
    $this->artisan('igr:quality:people')->assertSuccessful()->expectsOutputToContain('1');
    expect($old->refresh()->user_id)->toBe($this->mateo->id)->and($old->evidence_message_id)->toBe($said[2]->id)->and($old->people_at)->not->toBeNull()
        ->and($ai->refresh()->user_id)->toBeNull()->and($ai->people_at)->not->toBeNull()
        ->and(ConversationScore::withoutWorkspaceScope()->whereKey($far->id)->value('user_id'))->toBe($elsewhere->id)
        ->and($this->ai->requests)->toBe([]);
    // Ya no queda ninguna: correrlo otra vez no toca nada.
    $before = DB::table('ai_conversation_scores')->orderBy('id')->get()->all();
    $this->artisan('igr:quality:people')->assertSuccessful();
    expect(DB::table('ai_conversation_scores')->orderBy('id')->get()->all())->toEqual($before);
});

it('al abrir «Calidad» con notas de antes las completa ese mismo rato, y la pantalla lo dice', function () {
    Queue::fake([NameOldScores::class]);
    [$chat, $said] = $this->talk([['in', 'Hola'], [$this->mateo, 'Hola']]);
    $this->grade($chat, $said, 4, old: true);
    expect(tqOverview($this)['pending'])->toBe(1);
    Queue::assertPushed(NameOldScores::class, fn (NameOldScores $job): bool => $job->workspaceIdValue === $this->ws->id);
    // A quien no administra no se le habla de eso.
    expect(tqOverview($this, $this->mateo)['pending'])->toBe(0);
    (new NameOldScores($this->ws->id))->handle();
    expect(tqOverview($this)['pending'])->toBe(0)->and(array_column(tqOverview($this)['people'], 'name'))->toBe(['Mateo Cano']);
    Queue::assertPushed(NameOldScores::class, 1);
});

it('una tarjeta por persona en orden alfabético y sin puestos, con el promedio desde cinco chats', function () {
    $angela = $this->teammate('Ángela Díaz', WorkspaceRole::Marketing);
    $this->teammate('nora Peña');
    $this->teammate('Beto Solo Mira', WorkspaceRole::Viewer);
    $gone = $this->teammate('Zulma Ya No Está');
    foreach ([5, 5, 4, 5] as $n) {
        $this->attended($this->mateo, $n, ['topic' => 'Pedidos']);
    }
    $this->attended($this->sofia, 1);
    $this->attended($angela, 3);
    $this->attended($gone, 5);
    $this->ws->users()->detach($gone->id);

    $data = tqOverview($this);
    expect(array_column($data['people'], 'name'))->toBe(['Ángela Díaz', 'Mateo Cano', 'Sofía Martínez'])
        ->and(array_column($data['without'], 'name'))->toBe(['nora Peña', 'Paola Ruiz'])->and($data['without'][0]['id'])->toStartWith('usr_')
        // Con cuatro chats no se dice un promedio ni en qué le va bien.
        ->and($data['people'][1])->toMatchArray(['chats' => 4, 'average' => null, 'good' => [], 'help' => [], 'me' => false])
        ->and($data['people'][0])->not->toHaveKeys(['rank', 'position']);

    // El quinto es otra vez el mismo chat: sigue siendo uno.
    $again = ($this->in)(fn () => ConversationScore::query()->where('user_id', $this->mateo->id)->orderBy('id')->firstOrFail()->replicate(['latest'])->forceFill(['latest' => false, 'score' => 1]));
    ($this->in)(fn () => $again->save());
    expect(tqOverview($this)['people'][1])->toMatchArray(['chats' => 4, 'average' => null]);
    ($this->in)(fn () => $again->delete());

    // El quinto y dos más: lo que hace bien y en qué ayudarle, por temas.
    $this->attended($this->mateo, 2, ['topic' => 'Garantías']);
    $this->attended($this->mateo, 3, ['topic' => 'Cambios']);
    $this->attended($this->mateo, 3, ['topic' => 'Cambios']);
    $card = tqOverview($this)['people'][1];
    expect($card)->toMatchArray(['chats' => 7, 'average' => 3.86, 'low' => 1, 'excluded' => 0])
        ->and($card['good'])->toHaveCount(1)->and($card['good'][0])->toMatchArray(['name' => 'Pedidos', 'chats' => 4, 'average' => 4.75, 'low' => 0])
        ->and(array_column($card['help'], 'name'))->toBe(['Garantías', 'Cambios'])->and($card['help'][0]['low'])->toBe(1);

    // Solo las del periodo.
    $this->travel(10)->days();
    expect(tqOverview($this, null, '?days=7')['people'])->toBe([])->and(tqOverview($this)['people'])->toHaveCount(3)
        ->and(tqOverview($this, null, '?from=2026-12-10&to=2026-12-10')['people'])->toHaveCount(3)->and(tqOverview($this, null, '?from=2026-12-11&to=2026-12-12')['people'])->toBe([]);
    $this->actingAs($this->owner)->getJson("{$this->api}?days=12")->assertStatus(422);
    $this->actingAs($this->owner)->getJson("{$this->api}?from=2025-01-01&to=2026-12-12")->assertStatus(422);
});

it('«Esta nota no cuenta» cambia el promedio en todas partes, y se puede volver a contar', function () {
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    foreach ([4, 4, 4, 4] as $n) {
        $this->attended($this->mateo, $n, ['topic' => 'Pedidos']);
    }
    $wrong = $this->attended($this->mateo, 1, ['topic' => 'Pedidos', 'sentiment' => 'negative', 'resolution' => 'unresolved', 'outcome' => 'sale', 'outcome_value_ws' => '50000.00', 'wrong' => 2]);
    $chat = $wrong->conversation_id;
    $list = fn (string $q = '') => collect($this->actingAs($this->owner)->getJson("{$this->inbox}/conversations{$q}")->assertOk()->json('data'));
    $everywhere = function () use ($list, $chat): array {
        $agent = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/agent/quality")->assertOk();
        $card = tqOverview($this)['people'][0];
        Cache::flush();
        $results = ($this->in)(fn () => app(ConversationQuality::class)->average($this->ws->id, now()->subDays(30), now()->addDay()));

        return [
            'persona' => [$card['chats'], $card['average'], $card['low'], $card['excluded']],
            'desempeño' => [$agent->json('overview.scored'), $agent->json('overview.average'), $agent->json('overview.low'), $agent->json('overview.negative_rate'), $agent->json('overview.unresolved_rate')],
            'distribución' => array_values($agent->json('overview.distribution')), 'por día' => array_sum(array_column($agent->json('overview.daily'), 'chats')), 'los peores' => count($agent->json('overview.worst')),
            'tema' => [$agent->json('topics.0.chats'), $agent->json('topics.0.average')],
            'resultados' => [$results['scored'], $results['average']], 'semana' => ($this->in)(fn () => app(ConversationQuality::class)->weekFacts($this->ws->id))['week']['average'],
            'experiencia' => $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/agent/quality/review")->json('counts.pending'),
            'lista' => $list()->firstWhere('id', 'cnv_'.$chat)['quality_score'], 'nota baja' => $list('?quality=low')->count(),
            'grupos' => $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/segments/preview", ['definition' => ['op' => 'and', 'conditions' => [['type' => 'chat', 'field' => 'rating', 'operator' => 'lte', 'value' => 2]]]])->assertOk()->json('count'),
            // Una venta y de qué hablaron son hechos, no opiniones: siguen.
            'ventas' => $agent->json('overview.sales'),
        ];
    };
    $before = $everywhere();
    expect($before)->toEqual(['persona' => [5, 3.4, 1, 0], 'desempeño' => [5, 3.4, 1, 0.2, 0.2], 'distribución' => [1, 0, 0, 4, 0], 'por día' => 5, 'los peores' => 1, 'tema' => [5, 3.4],
        'resultados' => [5, 3.4], 'semana' => 3.4, 'experiencia' => 1, 'lista' => 1, 'nota baja' => 1, 'grupos' => 1, 'ventas' => 1]);

    $row = $this->actingAs($this->owner)->putJson("{$this->api}/scores/{$wrong->publicId()}/counted", ['counted' => false])->assertOk()->json('data');
    expect($row)->toMatchArray(['counted' => false, 'score' => 1])->and($row['excluded'])->toMatchArray(['by' => 'Paola Ruiz', 'me' => true]);
    expect($everywhere())->toEqual(['persona' => [4, null, 0, 1], 'desempeño' => [4, 4, 0, 0, 0], 'distribución' => [0, 0, 0, 4, 0], 'por día' => 4, 'los peores' => 0, 'tema' => [5, 4],
        'resultados' => [4, 4], 'semana' => 4.0, 'experiencia' => 0, 'lista' => null, 'nota baja' => 0, 'grupos' => 0, 'ventas' => 1]);
    // En el chat se ve que no cuenta y quién lo decidió.
    $detail = $this->actingAs($this->owner)->getJson("{$this->inbox}/conversations/cnv_{$chat}")->assertOk()->json('quality');
    expect($detail)->toMatchArray(['score' => 1, 'counted' => false, 'excluded_by' => 'Paola Ruiz', 'opens' => true]);

    // Dos toques no la registran dos veces, y se puede devolver.
    $this->putJson("{$this->api}/scores/{$wrong->publicId()}/counted", ['counted' => false])->assertOk();
    $this->putJson("{$this->api}/scores/{$wrong->publicId()}/counted", ['counted' => true])->assertOk()->assertJsonPath('data.counted', true)->assertJsonPath('data.excluded', null);
    expect($everywhere())->toEqual($before);
    $actions = AuditLog::query()->where('workspace_id', $this->ws->id)->whereIn('action', ['inbox.quality_excluded', 'inbox.quality_counted'])->orderBy('id')->pluck('action')->all();
    expect($actions)->toBe(['inbox.quality_excluded', 'inbox.quality_counted']);
});

it('un comentario siempre le llega a la persona, que lo lee en el chat y lo contesta en una línea', function () {
    // Con el ajuste apagado y la campana de los chats apagada también.
    ($this->in)(fn () => NoticePreference::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $this->mateo->id, 'settings' => ['conversations' => ['in_app' => false, 'push' => false]]]));
    $score = $this->attended($this->mateo, 2, ['topic' => 'Pedidos']);
    $row = $this->actingAs($this->owner)->putJson("{$this->api}/scores/{$score->publicId()}/comment", ['text' => '  Aquí podías ofrecerle otra fecha.  '])->assertOk()->json('data');
    expect($row['comment'])->toMatchArray(['text' => 'Aquí podías ofrecerle otra fecha.', 'by' => 'Paola Ruiz', 'me' => true, 'reply' => null])
        ->and($row['can'])->toMatchArray(['comment' => false, 'edit' => true, 'remove' => true, 'reply' => false])
        ->and((string) DB::table('ai_conversation_scores')->where('id', $score->id)->value('comment'))->not->toContain('otra fecha');

    $notice = ($this->in)(fn () => Notice::query()->where('user_id', $this->mateo->id)->sole());
    $chat = 'cnv_'.$score->conversation_id;
    expect($notice->kind)->toBe('conversation.quality_comment')->and($notice->title)->toBe('Paola Ruiz te dejó un comentario')->and($notice->body)->toBe('Sobre tu chat con Clara Rojas.')
        ->and($notice->url)->toBe("/w/{$this->ws->publicId()}/bandeja/{$chat}?nota={$score->publicId()}");

    // En el chat ve el comentario, sin la nota: el dueño no lo ha prendido.
    $detail = $this->actingAs($this->mateo)->getJson("{$this->inbox}/conversations/{$chat}")->assertOk();
    expect($detail->json('quality_comment'))->toMatchArray(['id' => $score->publicId(), 'text' => 'Aquí podías ofrecerle otra fecha.', 'by' => 'Paola Ruiz'])
        ->and($detail->json('quality'))->toMatchArray(['score' => null, 'reason' => null, 'opens' => false])->and($detail->json('quality.topic.name'))->toBe('Pedidos');
    // A los demás no les sale.
    ($this->in)(fn () => DB::table('conversations')->where('id', $score->conversation_id)->update(['assignee_id' => $this->sofia->id]));
    expect($this->actingAs($this->sofia)->getJson("{$this->inbox}/conversations/{$chat}")->assertOk()->json('quality_comment'))->toBeNull();
    expect($this->actingAs($this->owner)->getJson("{$this->inbox}/conversations/{$chat}")->json('quality_comment'))->toBeNull();

    $data = tqOverview($this, $this->mateo);
    expect($data['people'])->toBe([])->and($data['comments'])->toBe(['total' => 1, 'open' => 1]);
    $mine = $this->actingAs($this->mateo)->getJson("{$this->api}/comments")->assertOk()->json('data.0');
    expect($mine)->toMatchArray(['score' => null, 'reason' => null, 'low' => false])->and($mine['can'])->toMatchArray(['reply' => true, 'recheck' => false, 'count' => false]);

    $this->putJson("{$this->api}/scores/{$score->publicId()}/reply", ['text' => 'Listo, gracias'])->assertOk()->assertJsonPath('data.comment.reply.text', 'Listo, gracias')->assertJsonPath('data.can.reply', false);
    $this->putJson("{$this->api}/scores/{$score->publicId()}/reply", ['text' => 'Otra cosa'])->assertStatus(409);
    $answer = ($this->in)(fn () => Notice::query()->where('user_id', $this->owner->id)->sole());
    expect($answer->kind)->toBe('conversation.quality_reply')->and($answer->title)->toBe('Mateo Cano contestó tu comentario')
        ->and(tqOverview($this, $this->mateo)['comments'])->toBe(['total' => 1, 'open' => 0]);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/scores/{$score->publicId()}")->json('data.comment.reply.text'))->toBe('Listo, gracias');
});

it('quien lo escribió lo corrige mientras no se lo contesten, y quien administra lo puede quitar', function () {
    $admin = $this->teammate('Andrea Mora', WorkspaceRole::Admin);
    $score = $this->attended($this->mateo, 3);
    $url = "{$this->api}/scores/{$score->publicId()}/comment";
    $this->actingAs($admin)->putJson($url, ['text' => 'Bien, pero fata el precio'])->assertOk();
    $this->putJson($url, ['text' => 'Bien, pero falta el precio'])->assertOk()->assertJsonPath('data.comment.text', 'Bien, pero falta el precio');
    // Un solo aviso: lleva al comentario, que ya dice lo corregido.
    expect(($this->in)(fn () => Notice::query()->where('user_id', $this->mateo->id)->count()))->toBe(1);
    $this->actingAs($this->owner)->putJson($url, ['text' => 'El mío'])->assertStatus(409);
    $this->actingAs($this->mateo)->putJson("{$this->api}/scores/{$score->publicId()}/reply", ['text' => 'Entendido'])->assertOk();
    $this->actingAs($admin)->putJson($url, ['text' => 'Otra cosa'])->assertStatus(409);
    $this->deleteJson($url)->assertOk()->assertJsonPath('data.comment', null)->assertJsonPath('data.can.comment', true);
    expect($score->refresh())->reply->toBeNull()->replied_at->toBeNull();

    foreach ([['text' => ''], ['text' => '   '], ['text' => str_repeat('a', ConversationScore::COMMENT_MAX + 1)], []] as $bad) {
        $this->putJson($url, $bad)->assertStatus(422);
    }
});

it('solo se le comenta a otra persona que siga en el equipo', function () {
    $mine = $this->attended($this->owner, 4);
    [$chat, $said] = $this->talk([['in', 'Hola'], ['ai', 'Hola']]);
    $nobody = $this->grade($chat, $said, 4);
    $gone = $this->attended($this->sofia, 2);
    $this->ws->users()->detach($this->sofia->id);
    foreach ([$mine, $nobody, $gone] as $score) {
        expect($this->actingAs($this->owner)->getJson("{$this->api}/scores/{$score->publicId()}")->assertOk()->json('data.can.comment'))->toBeFalse();
        $this->putJson("{$this->api}/scores/{$score->publicId()}/comment", ['text' => 'Hola'])->assertStatus(409);
    }
    // La nota sigue diciendo de quién es, aunque ya no esté.
    expect($this->getJson("{$this->api}/scores/{$gone->publicId()}")->json('data.person'))->toMatchArray(['name' => 'Sofía Martínez', 'member' => false]);
});

it('la persona pide que revisen su nota una vez y se entera de en qué quedó', function () {
    $admin = $this->teammate('Andrea Mora', WorkspaceRole::Admin);
    $score = $this->attended($this->mateo, 2);
    $url = "{$this->api}/scores/{$score->publicId()}";
    $notices = fn ($user) => ($this->in)(fn () => Notice::query()->where('user_id', $user->id)->orderBy('id')->get()->map(fn (Notice $n) => [$n->kind, $n->title, $n->body])->all());

    // Apagado, ni la ve ni la puede pedir.
    $this->actingAs($this->mateo)->postJson("{$url}/recheck")->assertNotFound();
    $this->letPeopleSee();
    $this->getJson($url)->assertOk()->assertJsonPath('data.can.recheck', true)->assertJsonPath('data.score', 2);
    $this->postJson("{$url}/recheck", ['note' => 'El cliente se fue porque el pago falló'])->assertOk()->assertJsonPath('data.recheck.status', 'asked')->assertJsonPath('data.can.recheck', false);
    $this->postJson("{$url}/recheck")->assertStatus(409);
    $this->postJson("{$url}/recheck/keep")->assertForbidden();
    foreach ([$this->owner, $admin] as $who) {
        expect($notices($who))->toBe([['conversation.quality_recheck', 'Mateo Cano pide que revisen una nota', 'Es del chat con Clara Rojas. Decides si la nota se queda o deja de contar.']]);
    }
    $asked = tqOverview($this)['rechecks'];
    expect($asked)->toHaveCount(1)->and($asked[0]['recheck'])->toMatchArray(['status' => 'asked', 'note' => 'El cliente se fue porque el pago falló']);

    $this->actingAs($admin)->postJson("{$url}/recheck/keep")->assertOk()->assertJsonPath('data.recheck.status', 'kept')->assertJsonPath('data.counted', true);
    $this->postJson("{$url}/recheck/keep")->assertStatus(409);
    expect($notices($this->mateo))->toBe([['conversation.quality_rechecked', 'Revisaron la nota que pediste', 'Se queda como estaba. Es la del chat con Clara Rojas.']])->and(tqOverview($this)['rechecks'])->toBe([]);

    // Otra, y esta vez deja de contar.
    $other = $this->attended($this->mateo, 1);
    $this->actingAs($this->mateo)->postJson("{$this->api}/scores/{$other->publicId()}/recheck")->assertOk();
    $this->actingAs($admin)->putJson("{$this->api}/scores/{$other->publicId()}/counted", ['counted' => false])->assertOk()->assertJsonPath('data.recheck.status', 'removed');
    expect($notices($this->mateo)[1])->toBe(['conversation.quality_rechecked', 'Revisaron la nota que pediste', 'Ya no cuenta en tu promedio. Es la del chat con Clara Rojas.']);
    $this->actingAs($this->mateo)->postJson("{$this->api}/scores/{$other->publicId()}/recheck")->assertStatus(409);
});

it('cada quien ve lo suyo solo si el dueño lo prende, y nunca lo de otra persona', function () {
    foreach ([5, 5, 5, 4, 1] as $n) {
        $this->attended($this->mateo, $n);
    }
    $mine = $this->attended($this->mateo, 2);
    $hers = $this->attended($this->sofia, 1);
    // Un chat de Mateo que atendió Sofía la vez pasada y otro que atendió solo la IA.
    [$shared, $said] = $this->talk([['in', 'Hola'], [$this->sofia, 'Hola']], $this->mateo);
    $this->grade($shared, $said, 1);
    [$ai, $said] = $this->talk([['in', 'Hola'], ['ai', 'Hola']], $this->mateo);
    $this->grade($ai, $said, 1);
    // Una de antes, que todavía no se sabe de quién es.
    [$old, $said] = $this->talk([['in', 'Hola'], [$this->sofia, 'Hola']], $this->mateo);
    $this->grade($old, $said, 1, old: true);
    $person = fn ($user) => "{$this->api}/people/{$user->publicId()}/chats";
    $scores = fn () => collect($this->actingAs($this->mateo)->getJson("{$this->inbox}/conversations")->assertOk()->json('data'))->pluck('quality_score', 'id');

    $off = tqOverview($this, $this->mateo);
    expect($off)->toMatchArray(['manages' => false, 'people_see' => false, 'can_change' => false, 'people' => [], 'without' => [], 'rechecks' => []]);
    $this->getJson($person($this->mateo))->assertNotFound();
    $this->getJson("{$this->api}/scores/{$mine->publicId()}")->assertNotFound();
    // La nota de lo que atendió la IA la ve quien puede abrir ese chat, como siempre; la de una persona, no.
    expect($scores()->filter()->all())->toBe([$ai->publicId() => 1])
        ->and(collect($this->getJson("{$this->inbox}/conversations?quality=low")->json('data'))->pluck('id')->all())->toBe([$ai->publicId()])
        ->and($this->getJson("{$this->inbox}/conversations/cnv_{$mine->conversation_id}")->json('quality'))->toBeNull()
        ->and($this->getJson("{$this->inbox}/conversations/{$old->publicId()}")->json('quality'))->toBeNull();

    $this->letPeopleSee();
    $on = tqOverview($this, $this->mateo);
    expect(array_column($on['people'], 'name'))->toBe(['Mateo Cano'])->and($on['people'][0])->toMatchArray(['me' => true, 'chats' => 6, 'average' => 3.67])->and($on['without'])->toBe([]);
    expect($this->getJson($person($this->mateo))->assertOk()->json('data'))->toHaveCount(6);
    $this->getJson($person($this->sofia))->assertNotFound();
    $this->getJson("{$this->api}/scores/{$hers->publicId()}")->assertNotFound();
    expect($scores())->toHaveCount(9)->and($scores()[$shared->publicId()])->toBeNull()->and($scores()[$old->publicId()])->toBeNull()->and($scores()['cnv_'.$mine->conversation_id])->toBe(2)
        ->and($this->getJson("{$this->inbox}/conversations/cnv_{$mine->conversation_id}")->json('quality'))->toMatchArray(['score' => 2, 'opens' => true, 'person' => ['name' => 'Mateo Cano', 'me' => true]]);
    expect($this->getJson("{$this->inbox}/conversations/{$shared->publicId()}")->json('quality'))->toBeNull();
    // «Los peores chats» del agente con IA tampoco dejan ver la de otra persona.
    $worst = $this->getJson("/api/w/{$this->ws->publicId()}/agent/quality")->assertOk()->json('overview.worst');
    expect(array_column(array_column($worst, 'conversation'), 'id'))->not->toContain($shared->publicId())->toContain($ai->publicId());
});

it('solo quien es dueño prende «Que cada persona vea su calidad»; sin dueño, quienes administran', function () {
    $admin = $this->teammate('Andrea Mora', WorkspaceRole::Admin);
    foreach ([$admin, $this->mateo, $this->teammate('Marta', WorkspaceRole::Marketing)] as $who) {
        $this->actingAs($who)->putJson("{$this->api}/settings", ['people_see' => true])->assertForbidden();
    }
    expect(tqOverview($this, $admin)['can_change'])->toBeFalse()->and(QualityRules::peopleSee($this->ws->refresh()))->toBeFalse();
    ($this->in)(fn () => $this->ws->forceFill(['settings' => ['inbox' => ['close' => ['ask' => 'no']], 'otra' => 1]])->save());
    $this->actingAs($this->owner)->putJson("{$this->api}/settings", ['people_see' => true])->assertOk()->assertJsonPath('data.people_see', true);
    // No pisa lo demás que se guarda ahí.
    expect($this->ws->refresh()->settings)->toEqual(['inbox' => ['close' => ['ask' => 'no'], 'quality' => ['people_see' => true]], 'otra' => 1])
        ->and(AuditLog::query()->where('action', 'inbox.quality_people_see')->count())->toBe(1);
    $this->putJson("{$this->api}/settings", ['people_see' => 'tal vez'])->assertStatus(422);

    // Un negocio sin dueño: lo decide quien administra.
    DB::table('workspace_user')->where('workspace_id', $this->ws->id)->where('user_id', $this->owner->id)->delete();
    $this->actingAs($admin)->putJson("{$this->api}/settings", ['people_see' => false])->assertOk();
});

it('a quien ya no puede abrir el chat el aviso lo lleva a «Calidad», donde lee el comentario sin la frase del chat', function () {
    $score = $this->attended($this->mateo, 2);
    ($this->in)(fn () => DB::table('conversations')->where('id', $score->conversation_id)->update(['assignee_id' => $this->sofia->id]));
    $this->actingAs($this->owner)->putJson("{$this->api}/scores/{$score->publicId()}/comment", ['text' => 'Hablemos de este'])->assertOk();
    expect(($this->in)(fn () => Notice::query()->where('user_id', $this->mateo->id)->sole())->url)->toBe("/w/{$this->ws->publicId()}/bandeja?tab=metricas&ver=calidad");
    $row = $this->actingAs($this->mateo)->getJson("{$this->api}/comments")->assertOk()->json('data.0');
    expect($row['conversation'])->toMatchArray(['open' => false, 'contact' => null])->and($row['quote'])->toBeNull()->and($row['comment']['text'])->toBe('Hablemos de este');
});

it('los chats de una persona van por páginas y por tema, con las mismas consultas para uno que para veinte', function () {
    $this->attended($this->sofia, 5);
    $this->actingAs($this->owner);
    $url = fn ($user) => "{$this->api}/people/{$user->publicId()}/chats";
    $queries = function (string $path): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $json = $this->getJson($path)->assertOk()->json();
        DB::disableQueryLog();

        return [$json, count(DB::getQueryLog())];
    };
    $queries($url($this->sofia)); // lo que se queda guardado de la primera petición
    [, $one] = $queries($url($this->sofia));
    foreach (range(1, 23) as $i) {
        $this->attended($this->mateo, $i % 6 === 0 ? 1 : 4, ['topic' => $i % 2 === 0 ? 'Pedidos' : 'Garantías']);
    }
    [$first, $many] = $queries($url($this->mateo));
    expect($first['data'])->toHaveCount(20)->and($many)->toBe($one);
    $second = $this->getJson($url($this->mateo).'?before='.urlencode($first['next_before']))->assertOk()->json();
    $ids = array_column([...$first['data'], ...$second['data']], 'id');
    expect($second['data'])->toHaveCount(3)->and($second['next_before'])->toBeNull()->and(array_unique($ids))->toHaveCount(23);

    $topic = ($this->in)(fn () => ConversationTopic::query()->where('name', 'Pedidos')->sole());
    expect($this->getJson($url($this->mateo)."?topic={$topic->publicId()}")->json('data'))->toHaveCount(11)
        ->and($this->getJson($url($this->mateo).'?low=1')->json('data'))->toHaveCount(3)
        ->and($this->getJson($url($this->mateo)."?low=1&topic={$topic->publicId()}")->json('data'))->toHaveCount(3);
    $this->getJson($url($this->mateo).'?topic=act_otra')->assertNotFound();
});

it('lo que se dijeron se borra con el tiempo y con la persona, y en la copia de sus datos solo se dice que existe', function () {
    $score = $this->attended($this->mateo, 2, ['topic' => 'Pedidos']);
    $this->letPeopleSee();
    $this->actingAs($this->mateo)->postJson("{$this->api}/scores/{$score->publicId()}/recheck", ['note' => 'Por esto'])->assertOk();
    $this->actingAs($this->owner)->putJson("{$this->api}/scores/{$score->publicId()}/comment", ['text' => 'Un consejo'])->assertOk();
    $this->actingAs($this->mateo)->putJson("{$this->api}/scores/{$score->publicId()}/reply", ['text' => 'Gracias'])->assertOk();
    $contact = ($this->in)(fn () => Contact::query()->findOrFail($score->contact_id));
    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $contact));
    expect($export['chat_quality'])->toHaveCount(1)->and($export['chat_quality'][0])->toMatchArray(['score' => 2, 'topic' => 'Pedidos', 'reason' => 'Por qué salió así', 'comment' => '(nota interna del negocio)'])
        ->and(json_encode($export))->not->toContain('Un consejo')->not->toContain('Por esto');

    $this->travel(170)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect($score->refresh())->comment->toBe('Un consejo')->recheck_note->toBe('Por esto');
    $this->travel(11)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    // La nota, de quién es y si cuenta se quedan para las cifras.
    expect($score->refresh())->comment->toBeNull()->reply->toBeNull()->recheck_note->toBeNull()->reason->toBeNull()->score->toBe(2)->user_id->toBe($this->mateo->id);

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $contact));
    expect(DB::table('ai_conversation_scores')->where('id', $score->id)->exists())->toBeFalse();
});

it('al unir dos perfiles, la nota, el comentario y su aviso siguen en el chat que queda', function () {
    $score = $this->attended($this->mateo, 2);
    $this->actingAs($this->owner)->putJson("{$this->api}/scores/{$score->publicId()}/comment", ['text' => 'Un consejo'])->assertOk();
    // La misma persona escribió después desde otro perfil, y la atendió Mateo otra vez.
    $later = $this->attended($this->mateo, 5);
    ($this->in)(fn () => app(MergeContacts::class)->handle(Contact::query()->findOrFail($later->contact_id), Contact::query()->findOrFail($score->contact_id), 'manual'));
    $score->refresh();
    $kept = 'cnv_'.$later->refresh()->conversation_id;
    expect($score)->conversation_id->toBe($later->conversation_id)->contact_id->toBe($later->contact_id)->comment->toBe('Un consejo');
    $detail = $this->actingAs($this->mateo)->getJson("{$this->inbox}/conversations/{$kept}")->assertOk();
    expect($detail->json('quality_comment.id'))->toBe($score->publicId());
    // El encabezado y la lista dicen la nota más reciente.
    $this->actingAs($this->owner);
    expect($this->getJson("{$this->inbox}/conversations/{$kept}")->json('quality.score'))->toBe(5)
        ->and(collect($this->getJson("{$this->inbox}/conversations")->json('data'))->firstWhere('id', $kept)['quality_score'])->toBe(5);
    $url = ($this->in)(fn () => Notice::query()->where('user_id', $this->mateo->id)->sole())->url;
    expect($url)->toBe("/w/{$this->ws->publicId()}/bandeja/{$kept}?nota={$score->publicId()}");
    // Dos notas del mismo chat: un solo chat calificado.
    expect(tqOverview($this)['people'][0])->toMatchArray(['chats' => 1, 'average' => null]);
});

it('dos personas a la vez no se pisan: la segunda ve lo que ya decidió la primera', function () {
    $score = $this->attended($this->mateo, 2);
    // Alguien ya comentó entre que se abrió la pantalla y se envió.
    DB::table('ai_conversation_scores')->where('id', $score->id)->update(['commented_by' => $this->sofia->id, 'commented_at' => now(), 'comment' => encrypt('Primero', false)]);
    $this->actingAs($this->owner)->putJson("{$this->api}/scores/{$score->publicId()}/comment", ['text' => 'Segundo'])->assertStatus(409);
    expect($score->refresh()->comment)->toBe('Primero');
});

it('la cuenta de quién escribió va de cada chat a sus mensajes, sin recorrer los de todo el negocio', function () {
    $score = $this->attended($this->mateo, 4);
    $sql = [];
    DB::listen(function ($q) use (&$sql): void {
        $sql[] = $q->sql;
    });
    ScorePeople::complete($this->ws->id, [$score->id]);
    expect($sql[0])->toContain('`e`.`conversation_id` = `s`.`conversation_id`')->toContain('`e`.`workspace_id` = `s`.`workspace_id`')->toContain('`m`.`workspace_id` = `s`.`workspace_id`')
        ->and(count($sql))->toBeLessThanOrEqual(4);
    expect(($this->in)(fn () => Message::query()->count()))->toBe(2);
});
