<?php

declare(strict_types=1);

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\Fixes\FixHandler;
use App\Domain\Home\Brief\Fixes\FixRequest;
use App\Domain\Home\Brief\Fixes\FixResult;
use App\Domain\Home\Brief\Fixes\FixSheet;
use App\Domain\Home\Models\HomeBriefFix;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Home\Support\BriefFixtures;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class, BriefFixtures::class);

/*
 * Los arreglos de «Para hoy» que no son una campaña (0.89.0, docs/diseno/se-mantiene-solo.md §2.4): contestar una pregunta del agente ahí
 * mismo, prender algo y los de otros módulos, que registran el suyo con `FixHandler::TAG`. Lo que vale para todos: nadie sabe → lleva al
 * lugar; tocar dos veces no lo hace dos veces; si cambió desde que se abrió, se muestra antes.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));
});

function pointPost($t, string $key, string $what, array $body = [], ?User $as = null): TestResponse
{
    return $t->actingAs($as ?? $t->owner)->postJson("/api/w/{$t->ws->publicId()}/home/brief/{$key}/{$what}", $body);
}

function pointAsk($t, string $text, int $asks = 1, string $target = 'faq'): AgentQuestion
{
    return $t->inWs(fn () => AgentQuestion::query()->create(['workspace_id' => $t->ws->id, 'question' => $text, 'kind' => 'unknown', 'target' => $target, 'origin' => 'unanswered', 'question_hash' => sha1($text),
        'status' => 'pending', 'asks' => $asks, 'context' => ['situation' => $text, 'examples' => ['hola, '.$text]], 'proposed_answer' => 'Sí, los sábados.']));
}

/** Un arreglo de otro módulo, como lo registra la parte de automatizaciones. */
class SampleChangeFix implements FixHandler
{
    /** @var array{delay: int, applied: int} */
    public static array $flow = ['delay' => 60, 'applied' => 0];

    public function handles(BriefPoint $point): bool
    {
        return $point->fix['kind'] === 'flow_change';
    }

    public function sheet(Workspace $workspace, BriefPoint $point, FixRequest $request): FixSheet
    {
        return new FixSheet(
            title: 'Escríbeles antes', changes: [['label' => 'Primer mensaje', 'before' => self::$flow['delay'].' minutos', 'after' => '30 minutos']],
            approve: $request->can('manageMarketing') ? ['label' => 'Aplicar'] : null, edit: ['label' => 'Ver y ajustar', 'to' => 'flujos/fl_1'], decline: ['label' => 'No, gracias'], watch: ['delay' => self::$flow['delay']],
        );
    }

    public function act(string $mode, Workspace $workspace, BriefPoint $point, FixRequest $request, FixSheet $sheet): FixResult
    {
        if ($mode === 'decline') {
            return new FixResult(FixResult::DONE, 'Listo: no te lo volvemos a proponer.');
        }
        $before = self::$flow['delay'];
        self::$flow = ['delay' => 30, 'applied' => self::$flow['applied'] + 1];

        return new FixResult(FixResult::DONE, 'Listo: ahora sale a los 30 minutos.', 'flujos/fl_1', 'Ver la automatización', undo: true, refs: ['delay' => $before]);
    }

    public function undo(Workspace $workspace, HomeBriefFix $done, FixRequest $request): string
    {
        self::$flow['delay'] = (int) $done->result['refs']['delay'];

        return 'Listo: quedó como estaba.';
    }
}

function sampleFix(): void
{
    SampleChangeFix::$flow = ['delay' => 60, 'applied' => 0];
    app()->tag([SampleChangeFix::class], FixHandler::TAG);
}

it('una pregunta del agente se contesta ahí mismo y se sigue con la siguiente', function () {
    $this->strategyWorld(channels: ['whatsapp']);
    $second = pointAsk($this, '¿Abren los domingos?');
    $first = pointAsk($this, '¿Hacen envíos a Pasto?', 4);

    $sheet = pointPost($this, 'agent_questions', 'prepare')->assertOk()->assertJsonPath('point.fix.kind', 'answer')->json('sheet');
    expect($sheet['question'])->toMatchArray(['id' => $first->publicId(), 'question' => '¿Hacen envíos a Pasto?', 'asks' => 4, 'save_as' => 'faq', 'max' => 5000, 'proposed_answer' => 'Sí, los sábados.'])
        ->and($sheet['approve'])->toBe(['label' => 'Enseñárselo'])->and($sheet['decline'])->toBe(['label' => 'Que lo atienda mi equipo'])
        ->and($sheet['edit'])->toBe(['label' => 'Guardarla en otro lugar', 'to' => 'bandeja/agente?seccion=revisar&parte=preguntas']);

    // Sin respuesta no se guarda nada.
    pointPost($this, 'agent_questions', 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']])->assertUnprocessable()->assertJsonValidationErrors(['answer' => 'Escribe la respuesta']);
    $body = ['mode' => 'approve', 'input' => ['answer' => 'Sí, enviamos a todo Nariño.'], 'seen' => $sheet['seen']];
    $result = pointPost($this, 'agent_questions', 'apply', $body)->assertOk()->json('result');
    expect($result)->toMatchArray(['status' => 'done', 'message' => 'Listo: tu agente ya lo sabe.', 'more' => 'Contestar la siguiente', 'undo' => false, 'to' => 'bandeja/agente?seccion=conocimiento']);
    // Dos toques: la misma respuesta y una sola pregunta frecuente.
    pointPost($this, 'agent_questions', 'apply', $body)->assertOk()->assertJsonPath('result.message', $result['message']);
    $this->inWs(fn () => expect(KnowledgeSource::query()->where('kind', 'faq')->count())->toBe(1)->and($first->refresh()->status)->toBe('answered')->and($second->refresh()->status)->toBe('pending'));

    // La que sigue, en el mismo punto: con lo que se vio de la anterior no se contesta otra.
    $next = pointPost($this, 'agent_questions', 'prepare')->json('sheet');
    expect($next['question']['id'])->toBe($second->publicId())->and($next['seen']['subject'])->not->toBe($sheet['seen']['subject']);
    pointPost($this, 'agent_questions', 'apply', ['mode' => 'decline', 'seen' => $next['seen']])->assertOk()->assertJsonPath('result.message', 'Listo: cuando le pregunten eso, pasa el chat a tu equipo.')->assertJsonPath('result.more', null);
    $this->inWs(fn () => expect(AgentLesson::query()->where('status', 'active')->count())->toBe(1)->and($second->refresh()->saved_as)->toBe('handoff'));
    pointPost($this, 'agent_questions', 'prepare')->assertOk()->assertJsonPath('gone', true)->assertJsonPath('done.message', 'Listo: cuando le pregunten eso, pasa el chat a tu equipo.');
});

it('si otra persona ya la contestó, no se guarda dos veces: se muestra la que sigue', function () {
    $this->strategyWorld(channels: ['whatsapp']);
    pointAsk($this, '¿Abren los domingos?');
    $first = pointAsk($this, '¿Hacen envíos a Pasto?', 4);
    $seen = pointPost($this, 'agent_questions', 'prepare')->json('sheet.seen');
    // La contestó en «Por revisar» del agente.
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/agent/questions/{$first->publicId()}/answer", ['answer' => 'No.', 'save_as' => 'faq'])->assertOk();

    pointPost($this, 'agent_questions', 'apply', ['mode' => 'approve', 'input' => ['answer' => 'Sí.'], 'seen' => $seen])->assertOk()->assertJsonPath('changed', true)->assertJsonPath('sheet.question.question', '¿Abren los domingos?');
    expect($this->inWs(fn () => KnowledgeSource::query()->where('kind', 'faq')->count()))->toBe(1);
});

it('quien no enseña al agente no ve la pregunta ni la puede contestar', function () {
    $this->strategyWorld(channels: ['whatsapp']);
    pointAsk($this, '¿Hacen envíos a Pasto?');
    $seen = pointPost($this, 'agent_questions', 'prepare')->json('sheet.seen');
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    pointPost($this, 'agent_questions', 'prepare', [], $marketing)->assertOk()->assertExactJson(['gone' => true, 'done' => null]);
    pointPost($this, 'agent_questions', 'apply', ['mode' => 'approve', 'input' => ['answer' => 'Sí.'], 'seen' => $seen], $marketing)->assertOk()->assertJsonPath('gone', true);
    // Quien solo atiende chats no ve el Inicio.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    pointPost($this, 'agent_questions', 'prepare', [], $agent)->assertForbidden();
    $this->actingAs($agent)->getJson("/api/w/{$this->ws->publicId()}/home/brief")->assertForbidden();
    expect($this->inWs(fn () => KnowledgeSource::query()->count()))->toBe(0);
});

it('prende una estrategia con su cupón a la vista, y «Deshacer» la deja en pausa', function () {
    $this->strategyWorld(channels: ['email']);
    $this->onlyPoints([$this->point('activate_strategy:abandoned_cart', 'strategy', kind: 'flow', money: 1_250_000.0, payload: ['strategy' => 'abandoned_cart', 'basis' => 'Hubo 6 carritos abandonados.'], to: 'estrategias/abandoned_cart', ability: 'manageMarketing')]);
    $sheet = pointPost($this, 'activate_strategy:abandoned_cart', 'prepare')->assertOk()->json('sheet');
    // Un estimado nunca parece exacto, y debajo va de dónde sale, sin repetir la cifra.
    expect($sheet['title'])->toStartWith('Prende «')->and($sheet['figures'][0])->toMatchArray(['key' => 'stake', 'value' => 'Unos $1.300.000', 'hint' => 'Hubo 6 carritos abandonados.'])->and($sheet['preview']['kind'])->toBe('messages')
        ->and($sheet['steps'])->not->toBe([])->and($sheet['discount'])->toMatchArray(['percent' => 10, 'editable' => true, 'chosen' => null])->and($sheet['approve'])->toBe(['label' => 'Prender'])
        ->and($sheet['edit'])->toBe(['label' => 'Cambiar', 'to' => 'estrategias/abandoned_cart'])->and($sheet['blocked'])->toBeNull();

    // Con otro cupón se ve antes de prenderla; si no se ha visto así, se muestra.
    $input = ['discount' => 0];
    pointPost($this, 'activate_strategy:abandoned_cart', 'apply', ['mode' => 'approve', 'input' => $input, 'seen' => $sheet['seen']])->assertOk()->assertJsonPath('changed', true);
    $plain = pointPost($this, 'activate_strategy:abandoned_cart', 'prepare', ['input' => $input])->json('sheet');
    expect($plain['discount']['chosen'])->toBe(0);
    $result = pointPost($this, 'activate_strategy:abandoned_cart', 'apply', ['mode' => 'approve', 'input' => $input, 'seen' => $plain['seen']])->assertOk()->json('result');
    expect($result)->toMatchArray(['status' => 'done', 'undo' => true, 'to' => 'estrategias/abandoned_cart'])->and($result['message'])->toEndWith('ya está funcionando.');
    $flow = $this->inWs(fn () => Flow::query()->where('template_key', 'abandoned_cart')->sole());
    expect($flow->status)->toBe(Flow::ACTIVE)->and(json_encode($this->inWs(fn () => FlowVersion::query()->findOrFail($flow->current_version_id)->graph)))->not->toContain('"coupon"');
    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->toBe([]);

    pointPost($this, 'activate_strategy:abandoned_cart', 'undo')->assertOk()->assertJson(['message' => 'Quedó en pausa. Puedes volver a prenderla cuando quieras.']);
    expect($flow->refresh()->status)->toBe(Flow::PAUSED);
    // Vuelve a la lista, y la hoja dice que está en pausa.
    expect(pointPost($this, 'activate_strategy:abandoned_cart', 'prepare')->json('sheet.notes.0'))->toStartWith('La tenías en pausa');
});

it('si le falta algo para prenderse, dice qué y dónde se arregla', function () {
    $this->strategyWorld(channels: []);
    $this->onlyPoints([$this->point('activate_strategy:abandoned_cart', 'strategy', kind: 'flow', payload: ['strategy' => 'abandoned_cart'], to: 'estrategias/abandoned_cart', ability: 'manageMarketing')]);
    $sheet = pointPost($this, 'activate_strategy:abandoned_cart', 'prepare')->assertOk()->json('sheet');
    expect($sheet['blocked']['text'])->not->toBe('')->and($sheet['blocked']['action'])->toMatchArray(['to' => 'canales']);
    pointPost($this, 'activate_strategy:abandoned_cart', 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']])->assertUnprocessable()->assertJsonValidationErrors(['mode' => $sheet['blocked']['text']]);
    expect($this->inWs(fn () => Flow::query()->count()))->toBe(0);
});

it('lo que ya está prendido o no viene en el plan lo dice, con su salida', function () {
    $this->strategyWorld(channels: ['email']);
    // El plan no trae el programa de puntos.
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function allows(Workspace $workspace, string $module): bool
        {
            return $module !== 'loyalty';
        }

        public function limit(Workspace $workspace, string $key): ?int
        {
            return null;
        }

        public function planFor(Workspace $workspace): ?string
        {
            return 'tienda_inicio';
        }
    });
    $this->onlyPoints(array_map(fn (string $key) => $this->point('activate_strategy:'.$key, 'strategy', kind: 'flow', payload: ['strategy' => $key], ability: 'manageMarketing'), ['abandoned_cart', 'loyalty_points']));
    // La prende otra persona en «Estrategias» mientras la hoja estaba abierta.
    $seen = pointPost($this, 'activate_strategy:abandoned_cart', 'prepare')->json('sheet.seen');
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    pointPost($this, 'activate_strategy:abandoned_cart', 'apply', ['mode' => 'approve', 'seen' => $seen])->assertOk()->assertJsonPath('changed', true)
        ->assertJsonPath('sheet.blocked', ['text' => 'Ya está prendida.', 'action' => ['label' => 'Ver cómo quedó', 'to' => 'estrategias/abandoned_cart']]);
    expect($this->inWs(fn () => Flow::query()->count()))->toBe(1);

    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    expect(pointPost($this, 'activate_strategy:loyalty_points', 'prepare')->json('sheet.blocked'))->toMatchArray(['action' => ['label' => 'Ver planes', 'to' => 'facturacion']])
        // Quien no paga el plan no tiene un botón que no puede abrir.
        ->and(pointPost($this, 'activate_strategy:loyalty_points', 'prepare', [], $marketing)->assertJsonPath('point.key', 'activate_strategy:loyalty_points')->json('sheet.blocked.action'))->toBeNull();
});

it('con el número oficial dice que le manda los mensajes a Meta, y queda esperando su aprobación', function () {
    $this->strategyWorld(channels: []);
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    Http::fake(['graph.test/*' => fn ($r) => $r->method() === 'POST' ? Http::response(['id' => (string) random_int(1000, 99999), 'status' => 'PENDING', 'category' => 'MARKETING']) : Http::response(['data' => []])]);
    $id = $this->channel('whatsapp');
    $this->inWs(fn () => ChannelAccount::query()->whereKey($id)->sole()->forceFill(['external_id' => '1111', 'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'x']])->save());
    $this->onlyPoints([$this->point('activate_strategy:abandoned_cart', 'strategy', kind: 'flow', payload: ['strategy' => 'abandoned_cart'], ability: 'manageMarketing')]);

    $sheet = pointPost($this, 'activate_strategy:abandoned_cart', 'prepare')->assertOk()->json('sheet');
    expect($sheet['notes'])->toContain('Usa 2 mensajes de WhatsApp que Meta debe aprobar. Se los enviamos al prenderla y empieza sola cuando los apruebe.');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'message_templates'));
    expect(pointPost($this, 'activate_strategy:abandoned_cart', 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']])->assertOk()->json('result.message'))->toEndWith('empieza sola cuando Meta apruebe sus mensajes.');
});

it('prender lo que pide una recomendación la cierra, y deshacerlo la vuelve a abrir', function (string $library, bool $strategy) {
    $this->strategyWorld(channels: ['email']);
    $insight = $this->inWs(fn () => Insight::query()->create(['workspace_id' => $this->ws->id, 'detector_key' => 'essential_flow_inactive', 'severity' => 'warning', 'title' => 'Nadie recupera estas ventas', 'status' => 'new',
        'fingerprint' => Str::random(20), 'facts' => [], 'estimated_impact_ws' => 1_234_000, 'recommended_action' => ['kind' => 'activate_flow', 'label' => 'Prender', 'to' => 'flujos', 'payload' => ['library_key' => $library]]]));
    $key = 'insight:'.$insight->publicId();
    $sheet = pointPost($this, $key, 'prepare')->assertOk()->json('sheet');
    // La cifra de la hoja es la del punto.
    expect($sheet['figures'][0])->toMatchArray(['value' => 'Unos $1.200.000', 'hint' => 'Nadie recupera estas ventas'])->and($sheet['edit']['to'])->toBe($strategy ? 'estrategias/'.$library : 'flujos?tab=biblioteca&biblioteca='.$library)->and($sheet['blocked'])->toBeNull();
    pointPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']])->assertOk()->assertJsonPath('result.status', 'done');
    $flow = $this->inWs(fn () => Flow::query()->where('template_key', $library)->sole());
    expect($flow->status)->toBe(Flow::ACTIVE)->and($insight->refresh()->status)->toBe('actioned')->and($insight->recommended_action['done']['refs']['flows'])->toContain($flow->id);

    pointPost($this, $key, 'undo')->assertOk();
    expect($flow->refresh()->status)->toBe(Flow::PAUSED)->and($insight->refresh()->status)->toBe('seen');
})->with(['con estrategia' => ['second_purchase', true], 'sin estrategia' => ['post_purchase', false]]);

it('el arreglo de otro módulo: el antes y el después, aplicar, no gracias y deshacer', function () {
    $this->strategyWorld(channels: []);
    sampleFix();
    $this->onlyPoints([$this->point('flow_change:1', 'flows', kind: 'flow_change', payload: ['flow' => 'fl_1'], to: 'flujos/fl_1')]);
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home/brief")->assertOk()->assertJsonPath('points.0.fix', ['kind' => 'flow_change', 'to' => 'flujos/fl_1']);
    $sheet = pointPost($this, 'flow_change:1', 'prepare')->json('sheet');
    expect($sheet['changes'])->toBe([['label' => 'Primer mensaje', 'before' => '60 minutos', 'after' => '30 minutos']])->and($sheet['decline'])->toBe(['label' => 'No, gracias']);

    // Alguien lo cambió mientras tanto: se vuelve a mostrar.
    SampleChangeFix::$flow['delay'] = 45;
    $again = pointPost($this, 'flow_change:1', 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']])->assertOk()->assertJsonPath('changed', true)->json('sheet');
    expect($again['changes'][0]['before'])->toBe('45 minutos')->and(SampleChangeFix::$flow['applied'])->toBe(0);
    foreach ([1, 2] as $_) {
        pointPost($this, 'flow_change:1', 'apply', ['mode' => 'approve', 'seen' => $again['seen']])->assertOk()->assertJsonPath('result.message', 'Listo: ahora sale a los 30 minutos.');
    }
    expect(SampleChangeFix::$flow)->toBe(['delay' => 30, 'applied' => 1]);
    pointPost($this, 'flow_change:1', 'undo')->assertOk()->assertJson(['message' => 'Listo: quedó como estaba.']);
    expect(SampleChangeFix::$flow['delay'])->toBe(45);

    // Un botón que la hoja no ofrece no existe por la API.
    $seen = pointPost($this, 'flow_change:1', 'prepare')->json('sheet.seen');
    pointPost($this, 'flow_change:1', 'apply', ['mode' => 'request', 'seen' => $seen])->assertForbidden();
    pointPost($this, 'flow_change:1', 'apply', ['mode' => 'borrar_todo', 'seen' => $seen])->assertForbidden();
    pointPost($this, 'flow_change:1', 'apply', ['mode' => 'decline', 'seen' => $seen])->assertOk()->assertJsonPath('result.status', 'done')->assertJsonPath('result.undo', false);
    pointPost($this, 'flow_change:1', 'undo')->assertUnprocessable();
});

it('sin quien sepa dejarlo listo, y en lo que se arregla en otra pantalla, el botón lleva al lugar', function () {
    $this->strategyWorld(channels: []);
    $this->onlyPoints([$this->point('flow_change:1', 'flows', kind: 'flow_change', to: 'flujos/fl_1'), $this->point('ver', 'money', to: 'cobros')]);
    $points = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home/brief")->assertOk()->json('points');
    expect(array_column(array_column($points, 'fix'), 'kind'))->toBe(['link', 'link']);
    foreach (['flow_change:1', 'ver'] as $key) {
        pointPost($this, $key, 'prepare')->assertOk()->assertJsonPath('sheet', null)->assertJsonPath('point.key', $key);
        pointPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => []])->assertUnprocessable();
    }
});

it('un punto que ya no está lo dice, sin inventar un resultado', function () {
    $this->strategyWorld(channels: []);
    $this->onlyPoints([]);
    pointPost($this, 'insight:ins_NOEXISTE', 'prepare')->assertOk()->assertExactJson(['gone' => true, 'done' => null]);
    pointPost($this, 'insight:ins_NOEXISTE', 'apply', ['mode' => 'approve', 'seen' => []])->assertOk()->assertExactJson(['gone' => true, 'done' => null]);
    pointPost($this, 'insight:ins_NOEXISTE', 'undo')->assertUnprocessable();
    expect($this->inWs(fn () => HomeBriefFix::query()->count()))->toBe(0);
});

it('un aviso abre su punto aunque la persona ya lo haya quitado de su lista', function () {
    $this->strategyWorld(channels: []);
    sampleFix();
    $this->onlyPoints([$this->point('flow_change:1', 'flows', kind: 'flow_change', to: 'flujos/fl_1')]);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/home/today/dismiss", ['key' => 'flow_change:1', 'reason' => 'later'])->assertOk();
    pointPost($this, 'flow_change:1', 'prepare')->assertOk()->assertJsonPath('sheet.title', 'Escríbeles antes');
});

it('dos personas a la vez no aprueban lo mismo: la segunda espera y, si tarda, lo dice', function () {
    $this->strategyWorld(channels: []);
    sampleFix();
    Sleep::fake(syncWithCarbon: true);
    $this->onlyPoints([$this->point('flow_change:1', 'flows', kind: 'flow_change', to: 'flujos/fl_1')]);
    $seen = pointPost($this, 'flow_change:1', 'prepare')->json('sheet.seen');
    $lock = Cache::lock('igr:home:fix:'.$this->ws->id.':'.sha1('flow_change:1'), 150);
    expect($lock->get())->toBeTrue();
    pointPost($this, 'flow_change:1', 'apply', ['mode' => 'approve', 'seen' => $seen])->assertUnprocessable()->assertJsonValidationErrors(['key' => 'Alguien de tu equipo']);
    expect(SampleChangeFix::$flow['applied'])->toBe(0);
    $lock->release();
});

it('lo que se manda en una hoja tiene límites', function () {
    $this->strategyWorld(channels: []);
    sampleFix();
    $this->onlyPoints([$this->point('flow_change:1', 'flows', kind: 'flow_change', to: 'flujos/fl_1')]);
    pointPost($this, 'flow_change:1', 'prepare', ['input' => ['answer' => str_repeat('a', 5001)]])->assertUnprocessable()->assertJsonValidationErrors('input.answer');
    pointPost($this, 'flow_change:1', 'prepare', ['input' => ['replaces' => [['x' => 1]]]])->assertUnprocessable();
    pointPost($this, 'flow_change:1', 'apply', ['mode' => 'approve', 'seen' => ['delay' => ['x']]])->assertUnprocessable();
    pointPost($this, 'flow_change:1', 'apply', ['mode' => 'Approve; drop', 'seen' => []])->assertUnprocessable()->assertJsonValidationErrors('mode');
    pointPost($this, 'flow_change:1', 'apply', ['mode' => 'approve'])->assertUnprocessable()->assertJsonValidationErrors('seen');
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/home/brief/seen", ['keys' => ['flow_change:1']])->assertNoContent();
    expect(DB::table('home_brief_states')->where('user_id', $this->owner->id)->sole()->seen_at)->not->toBeNull();
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home/brief")->assertJsonPath('points.0.seen', true);
});
