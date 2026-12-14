<?php

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\Notice;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Services\Leads\Support\StageRules;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * El agente por etapa del embudo (0.46.0, inteligencia.md §6.19): en el contexto del turno lee lo que hace en la etapa
 * del lead y sus preguntas, y con «Mover la etapa» prendido pasa al lead a una etapa siguiente cuando el chat lo muestra.
 * Nunca hacia atrás ni a ganado o perdido. De punta a punta con el webhook de Meta, como «ordenar el chat».
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class, RememberConversation::class, LearnFromTeam::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    $this->graph = [];
    Http::fake(['graph.test/*' => function (HttpRequest $request) {
        $this->graph[] = json_decode($request->body(), true);

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
    }]);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 8,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false],
        'organize' => ['labels' => ['enabled' => false, 'list' => []], 'fields' => ['enabled' => false], 'notes' => ['enabled' => false, 'when' => null],
            'close' => ['enabled' => false, 'when' => null], 'stage' => ['enabled' => true]]]));
    $this->pipeline = ($this->in)(function () {
        $p = Pipelines::default($this->ws->id);
        $p->forceFill(['stage_rules' => StageRules::normalize(['stages' => [
            'contacted' => ['goal' => 'Averigua qué servicio necesita y para cuándo', 'questions' => ['¿Qué servicio necesitas?', '¿Para cuándo?']],
            'qualified' => ['advance_when' => 'Dijo el servicio, la fecha y el presupuesto'],
        ]], $p->stages)])->save();

        return $p;
    });
    $this->lead = ($this->in)(fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'pipeline_id' => $this->pipeline->id, 'contact_id' => $this->contact->id,
        'stage' => 'contacted', 'stage_changed_at' => now()->subHour(), 'origin' => 'whatsapp', 'score' => 30, 'temperature' => 'warm', 'score_reasons' => [],
        'source' => ['channel' => 'direct'], 'last_activity_at' => now(), 'owner_id' => $this->owner->id]));
});

function stageSays($test, string $text): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);

    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

function stageLead($test): Lead
{
    return ($test->in)(fn () => Lead::query()->findOrFail($test->lead->id));
}

/** @return list<array<string, mixed>> lo que respondió `move_lead_stage` en cada llamada del turno */
function stageToolResults($test): array
{
    $turn = ($test->in)(fn () => AgentTurn::query()->latest('id')->firstOrFail());
    $calls = array_values(array_filter((array) $turn->tool_calls, fn (array $c) => $c['name'] === 'move_lead_stage'));

    return array_map(fn (array $c) => (array) json_decode((string) $c['output'], true), $calls);
}

/** Lo que el agente lee del turno: el system y los mensajes, en un solo texto. */
function stagePrompt(FakeAiGateway $ai): string
{
    $request = $ai->requests[0]['request'];

    return json_encode([$request->system, $request->messages], JSON_UNESCAPED_UNICODE) ?: '';
}

it('lee lo que hace en la etapa y sus preguntas, y a cuáles puede pasar', function () {
    $ai = FakeAiGateway::install()->reply('¡Hola Ana! ¿Qué servicio necesitas?');
    stageSays($this, 'Hola, quiero información');

    $prompt = stagePrompt($ai);
    expect($ai->requests[0]['tools'])->toContain('move_lead_stage')
        ->and($prompt)->toContain('etapa «Contactado»')
        ->toContain('Averigua qué servicio necesita y para cuándo')
        ->toContain('1. ¿Qué servicio necesitas? 2. ¿Para cuándo?')
        ->toContain('qualified («Calificado»): cuando Dijo el servicio, la fecha y el presupuesto')
        ->toContain('proposal («Propuesta»)')
        // Nunca ganado ni perdido, ni hacia atrás.
        ->not->toContain('won («')->not->toContain('new («Nuevo»)');
    // La regla del system menciona la herramienta, que es la misma para todos (la caché del prompt no se rompe).
    expect($ai->requests[0]['request']->system)->toContain('move_lead_stage');
});

it('pasa al lead a la etapa siguiente con el motivo, la historia del chat y el aviso a quien lo tiene', function () {
    FakeAiGateway::install()
        ->callTool('move_lead_stage', ['stage' => 'qualified', 'reason' => 'Necesita asesoría laboral para el lunes y su presupuesto es 2 millones; su correo es ana@ejemplo.com'])
        ->reply('Perfecto, te paso la propuesta en un momento.');
    stageSays($this, 'Es asesoría laboral, para el lunes, tengo 2 millones');

    $lead = stageLead($this);
    expect($lead->stage)->toBe('qualified');
    $activity = ($this->in)(fn () => LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'stage')->sole());
    expect($activity->actor)->toBe('ai')
        ->and($activity->data)->toMatchArray(['from' => 'contacted', 'to' => 'qualified'])
        ->and($activity->data['why'])->toContain('asesoría laboral')->not->toContain('ana@ejemplo.com');

    $event = ($this->in)(fn () => ConversationEvent::query()->where('kind', 'lead_stage')->sole());
    expect($event->actor)->toBe('ai')->and($event->data)->toMatchArray(['from' => 'contacted', 'to' => 'qualified', 'label' => 'Calificado']);
    $turn = ($this->in)(fn () => AgentTurn::query()->sole());
    expect($turn->validation['organize'])->toBe([['kind' => 'stage', 'from' => 'contacted', 'to' => 'qualified', 'label' => 'Calificado']]);

    $notice = ($this->in)(fn () => Notice::query()->where('kind', 'lead.ai_stage')->sole());
    expect($notice->user_id)->toBe($this->owner->id)
        ->and($notice->title)->toContain('Calificado');

    // La historia del chat lo dice.
    $chatId = ($this->in)(fn () => Conversation::query()->where('contact_id', $this->contact->id)->sole()->publicId());
    $chat = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chatId}")->assertOk();
    $line = collect($chat->json('events'))->firstWhere('kind', 'lead_stage');
    expect($line['actor']['kind'])->toBe('ai')->and($line['data'])->toMatchArray(['from' => 'contacted', 'to' => 'qualified', 'stage' => 'Calificado'])
        ->and($line['data']['reason'])->toContain('asesoría laboral')->not->toContain('ana@ejemplo.com');
});

it('no mueve hacia atrás, ni a ganado, ni dos veces en el mismo mensaje', function () {
    FakeAiGateway::install()
        ->callTool('move_lead_stage', ['stage' => 'new', 'reason' => 'x'])
        ->callTool('move_lead_stage', ['stage' => 'won', 'reason' => 'Dijo que compra'])
        ->callTool('move_lead_stage', ['stage' => 'qualified', 'reason' => 'Dio todo'])
        ->callTool('move_lead_stage', ['stage' => 'proposal', 'reason' => 'Otra vez'])
        ->reply('Listo.');
    stageSays($this, 'Sí, lo compro');

    expect(stageLead($this)->stage)->toBe('qualified');
    $results = stageToolResults($this);
    expect($results)->toHaveCount(4)->and($results[0]['ok'])->toBeFalse()->and($results[1]['ok'])->toBeFalse()
        ->and($results[2]['ok'])->toBeTrue()
        ->and($results[3])->toMatchArray(['ok' => false, 'note' => 'Ya la moviste en este mensaje.']);
});

it('apagado no ofrece la herramienta, pero sí lee lo que hace en la etapa', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['organize' => null]));
    $ai = FakeAiGateway::install()->reply('¡Hola!');
    stageSays($this, 'Hola');

    expect($ai->requests[0]['tools'])->not->toContain('move_lead_stage')
        ->and(stagePrompt($ai))->toContain('Averigua qué servicio necesita')->not->toContain('pásala con move_lead_stage');
});

it('sin lead abierto no lee nada del embudo y la herramienta no mueve a nadie', function () {
    ($this->in)(fn () => Lead::query()->whereKey($this->lead->id)->update(['stage' => 'lost', 'lost_at' => now()]));
    $ai = FakeAiGateway::install()->callTool('move_lead_stage', ['stage' => 'qualified', 'reason' => 'x'])->reply('¡Hola!');
    stageSays($this, 'Hola');

    expect(stagePrompt($ai))->not->toContain('etapa «')
        ->and(stageToolResults($this)[0]['ok'])->toBeFalse()
        ->and(stageLead($this)->stage)->toBe('lost');
});

it('en «Pruébalo» usa la etapa elegida y dice a cuál habría pasado sin tocar nada', function () {
    FakeAiGateway::install()->callTool('move_lead_stage', ['stage' => 'proposal', 'reason' => 'Dio el presupuesto'])->reply('¡Perfecto!');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", [
        'messages' => [['role' => 'user', 'content' => 'Tengo 2 millones de presupuesto']],
        'situation' => ['stage' => 'qualified'],
    ])->assertOk();

    expect($res->json('organize'))->toBe([['kind' => 'stage', 'from' => 'qualified', 'to' => 'proposal', 'label' => 'Propuesta', 'reason' => 'Dio el presupuesto']])
        ->and(stageLead($this)->stage)->toBe('contacted')
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'lead_stage')->count()))->toBe(0);
});

it('se prende en borrador desde los ajustes del agente y vale al publicar', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['organize' => null]));
    $base = ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 8];
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", $base + ['draft' => true, 'organize' => ['stage' => ['enabled' => true]]])
        ->assertOk()->assertJsonPath('settings.organize.stage', ['enabled' => true]);
    expect(($this->in)(fn () => AgentSettings::current($this->ws->id))->organizeRules()['stage']['enabled'])->toBeFalse();

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/publish")->assertOk();
    expect(($this->in)(fn () => AgentSettings::current($this->ws->id))->organizeRules()['stage']['enabled'])->toBeTrue();
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", $base + ['draft' => true, 'organize' => ['stage' => ['enabled' => 'quizá']]])
        ->assertUnprocessable()->assertJsonValidationErrors('organize.stage.enabled');
});
