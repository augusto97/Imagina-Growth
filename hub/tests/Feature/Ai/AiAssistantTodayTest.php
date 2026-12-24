<?php

declare(strict_types=1);

use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Intelligence\Ai\Features\Assistant\AssistantToday;
use App\Domain\Intelligence\Ai\Features\Models\AskDataQuery;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Home\Support\BriefFixtures;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class, BriefFixtures::class);

/*
 * «¿Qué hago hoy?» en «Pregúntale a la IA» (0.89.0, docs/diseno/se-mantiene-solo.md §2.1): lo mismo que «Para hoy» del Inicio, con las mismas
 * cifras, en el mismo orden y con el mismo botón. Nunca otra lista, y también sin IA.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00', 'America/Bogota'));
    $this->strategyWorld(site: false, channels: []);
    $this->ai = FakeAiGateway::install();
});

function askToday($t, string $question, ?string $as = null): array
{
    return $t->actingAs($as !== null ? $t->{$as} : $t->owner)->postJson("/api/w/{$t->ws->publicId()}/ai/assistant", ['question' => $question, 'page' => ['kind' => 'home']])->assertCreated()->json();
}

/** Tres puntos de ejemplo y uno más, que no cabe entre los primeros. */
function todayPoints($t): void
{
    $t->onlyPoints([
        $t->point('insight:ins_1', 'insights', BriefPoint::GAIN, kind: 'campaign', money: 300_000, title: '49 clientes valiosos llevan más de lo normal sin comprar',
            payload: ['segments' => ['sg_1'], 'about' => 'el grupo', 'email' => 'winback_1']),
        $t->point('agent_questions', 'agent', BriefPoint::GAIN, kind: 'answer', payload: ['question' => 'aqs_1'], title: 'Tu agente tiene 2 preguntas para ti'),
        $t->point('contact_leads', 'money', BriefPoint::LOSING, to: 'hoy?ver=embudo', title: '9 posibles clientes por atender hoy'),
        $t->point('review', 'agent', BriefPoint::IMPROVE),
    ]);
}

it('responde la misma lista del Inicio, con el botón de cada punto y sin llamar a la IA', function () {
    todayPoints($this);
    $res = askToday($this, '¿Qué hago hoy?');
    $home = $this->getJson("/api/w/{$this->ws->publicId()}/home")->json('today.points');

    expect($res['status'])->toBe('answered')->and($res['source'])->toBe('today')->and($res['fallback_reason'])->toBeNull()
        ->and($res['answer'])->toContain('Queda 1 pendiente más en tu Inicio')
        ->and(array_map(fn (array $s) => [$s['text'], $s['why'], $s['action']], $res['steps']))->toBe(array_map(fn (array $p) => [$p['title'], $p['why'], $p['action']], $home))
        // Lo que se arregla en su propia pantalla va directo; lo demás abre el arreglo en el Inicio.
        ->and(array_column($res['steps'], 'path'))->toBe(['hoy?ver=embudo', '?punto=insight%3Ains_1', '?punto=agent_questions'])
        ->and($this->ai->requests)->toBe([])
        // Mañana ya no es esa: no queda en el historial de preguntas.
        ->and(AskDataQuery::query()->withoutGlobalScopes()->count())->toBe(0);

    // Con la IA apagada responde igual.
    $this->ai->enabled = false;
    expect(askToday($this, 'que debo hacer hoy'))->toMatchArray(['status' => 'answered', 'steps' => $res['steps']]);
});

it('reconoce la pregunta de muchas formas, y deja a la IA lo que pregunta por algo en particular', function () {
    foreach (['¿Qué hago hoy?', 'que hago hoy', 'Hola, ¿qué tengo que hacer hoy?', '¿Qué debería hacer hoy para vender más?', '¿Qué debería hacer hoy para conseguir más clientes?', '¿Por dónde empiezo hoy?',
        '¿Qué tengo pendiente?', 'Dime mis pendientes de hoy', '¿Cuáles son las prioridades de hoy?', 'Hoy qué me toca hacer', '¿Qué hay pendiente para hoy?', '¿qué atiendo primero hoy?', 'Buenos días, qué hacemos hoy'] as $question) {
        expect(AssistantToday::asks($question))->toBeTrue("«{$question}» pregunta por el día");
    }
    foreach (['¿Qué ventas hay hoy?', '¿Cuántos chats atendió la IA hoy?', '¿Qué clientes tengo hoy?', '¿Qué hago hoy con Ana Gómez?', '¿Qué campaña hago hoy?', '¿Qué leads atiendo primero hoy?', '¿Qué hago?', '¿Cómo empiezo?',
        '¿Qué hago hoy para vender más zapatos?', '¿Cómo me fue hoy?', '¿Qué hay para hoy en la agenda?', 'Hoy no pude conectar WhatsApp', '¿Qué vendí hoy?', 'Hola'] as $question) {
        expect(AssistantToday::asks($question))->toBeFalse("«{$question}» pregunta por otra cosa");
    }
});

it('si lo pregunta de otra forma y la IA lo entiende, sale la lista y no la que escriba la IA', function () {
    todayPoints($this);
    $this->ai->replyJson(['answer' => 'Escríbele a tus clientes y revisa el inventario.', 'steps' => [['text' => 'Revisa tu inventario.', 'page' => 'home', 'ref' => '']], 'action' => ['kind' => 'today', 'prompt' => '']]);
    $res = askToday($this, 'Tengo una hora libre, ¿en qué la uso para que me rinda el negocio?');

    expect($res['source'])->toBe('today')->and(array_column($res['steps'], 'text'))->toBe(['9 posibles clientes por atender hoy', '49 clientes valiosos llevan más de lo normal sin comprar', 'Tu agente tiene 2 preguntas para ti'])
        ->and($res['answer'])->not->toContain('inventario')->and($res['actions'])->toBe([])->and($this->ai->requests)->toHaveCount(1);
});

it('la IA conoce los puntos de hoy y puede nombrar sus cifras en cualquier otra pregunta', function () {
    todayPoints($this);
    $this->ai->replyJson(['answer' => 'Tienes 49 clientes valiosos sin comprar: puedes escribirles hoy.', 'steps' => [], 'action' => ['kind' => 'none', 'prompt' => '']]);
    $res = askToday($this, '¿A quién le escribo para recuperar ventas?');

    $messages = $this->ai->requests[0]['request']->messages;
    expect($res['source'])->toBe('ai')->and($res['answer'])->toContain('49 clientes')
        ->and((string) end($messages)['content'])->toContain('Para hoy')->toContain('49 clientes valiosos llevan más de lo normal sin comprar')->toContain('9 posibles clientes por atender hoy');
});

it('sin nada pendiente lo dice, con cómo fue ayer', function () {
    $this->onlyPoints([]);
    DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'conversation_id' => strtoupper((string) Str::ulid()), 'mode' => 'auto', 'status' => 'replied',
        'is_test' => false, 'created_at' => $at = CarbonImmutable::parse('2026-11-17 15:00', 'America/Bogota')->utc(), 'updated_at' => $at]);

    expect(askToday($this, '¿Qué hago hoy?'))->toMatchArray(['answer' => 'Hoy no hay nada por arreglar. Ayer la IA atendió 1 chat y lo resolvió sola.', 'steps' => [], 'source' => 'today']);
});

it('lo que grita en rojo y los chats que esperan van antes, como en el Inicio', function () {
    todayPoints($this);
    $channel = $this->channel('whatsapp', 'error');
    $contact = strtoupper((string) Str::ulid());
    DB::table('contacts')->insert(['id' => $contact, 'workspace_id' => $this->ws->id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('conversations')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $contact, 'channel_account_id' => $channel, 'status' => 'open', 'ai_mode' => 'auto', 'ai_hold' => 'handoff',
        'awaiting_since' => now()->subHour(), 'last_inbound_at' => now()->subHour(), 'last_message_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);

    $steps = askToday($this, '¿Qué hago hoy?')['steps'];
    expect($steps[0])->toMatchArray(['text' => 'Tu WhatsApp está desconectado', 'path' => 'canales'])
        ->and($steps[1])->toMatchArray(['text' => '1 chat espera a una persona', 'path' => 'bandeja'])
        ->and($steps[2]['text'])->toBe('9 posibles clientes por atender hoy')
        ->and($steps)->toHaveCount(5);
});

it('cada persona ve lo que puede atender', function () {
    $this->onlyPoints([$this->point('payments', 'money', BriefPoint::LOSING, ability: 'manageBilling', title: 'Un pago por revisar'), $this->point('insight:ins_1', 'insights', ability: 'manageMarketing', title: 'Escríbeles a tus clientes')]);
    $this->marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);

    expect(array_column(askToday($this, '¿Qué hago hoy?', 'marketing')['steps'], 'text'))->toBe(['Escríbeles a tus clientes'])
        ->and(array_column(askToday($this, '¿Qué hago hoy?')['steps'], 'text'))->toBe(['Un pago por revisar', 'Escríbeles a tus clientes']);
});
