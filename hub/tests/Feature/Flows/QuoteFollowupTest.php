<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Support\RunOver;
use App\Domain\Flows\Support\TriggerQuote;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Flows\Support\FlowFixtures;

require_once __DIR__.'/../SalesQuotes/QuoteFixtures.php';

/*
 * «Cotización sin respuesta» (la 22) con las cotizaciones que se mandan por el chat (0.92.0): un recorrido por cotización, también sin
 * lead, que termina cuando la persona contesta, y mensajes con el enlace, el número y hasta cuándo vale.
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    Queue::fake([DeliverTeamNotice::class]);
    $this->ana = $this->contact;
    $this->fake = FakeMessageDispatcher::install();
    // Un martes: el 14 es jueves y el 17, domingo.
    $this->travelTo(CarbonImmutable::parse('2027-01-12 09:00', 'America/Bogota'));
});

function qfuIn($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

function qfuFlow($test): Flow
{
    return qfuIn($test, function () {
        $made = app(CreateFlowFromLibrary::class)->handle('quote_followup', true);
        expect($made['issues'])->toBe([])->and($made['activated'])->toBeTrue();

        return $made['flow'];
    });
}

/** Una automatización propia, activa, con esos pasos en cadena (`wait_event` sigue por «pasó»). */
function qfuOwn($test, string $event, array $nodes, string $mode = 'every_days'): Flow
{
    $ids = ['trigger', ...array_column($nodes, 'id')];
    $edges = [];
    foreach (array_slice($ids, 1) as $i => $id) {
        $edges[] = ['from' => $ids[$i], 'to' => $id] + (($nodes[$i - 1]['type'] ?? '') === 'wait_event' ? ['branch' => 'event'] : []);
    }

    return qfuIn($test, function () use ($event, $nodes, $edges, $mode) {
        $flow = app(SaveFlow::class)->handle(null, [
            'name' => 'Propia', 'trigger' => ['type' => 'event', 'event' => $event, 'filters' => []], 'reentry_policy' => ['mode' => $mode, 'days' => 30],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ...$nodes], 'edges' => $edges],
        ])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
}

function qfuWait(int $days = 2): array
{
    return ['id' => 'w', 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => $days, 'unit' => 'days']]];
}

function qfuSend(): array
{
    return ['id' => 'wa', 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_quote_followup_1', 'kind' => 'marketing']];
}

/** @return list<FlowRun> del más viejo al más nuevo */
function qfuRuns($test): array
{
    return qfuIn($test, fn () => FlowRun::query()->orderBy('started_at')->orderBy('id')->get()->all());
}

/** @return list<OutboundMessage> lo que mandaron las automatizaciones, sin la copia que recibe quien acepta */
function qfuTold($test): array
{
    return array_values(array_filter($test->fake->dispatched, fn (OutboundMessage $m) => $m->sourceType === 'flow'));
}

/** Pasan esos días y corre el programador. */
function qfuDays($test, int $days): void
{
    $test->travel($days)->days();
    $test->travel(5)->minutes();
    $test->flowTick();
}

function qfuLead($test, string $stage = 'contacted'): Lead
{
    return qfuIn($test, function () use ($test, $stage) {
        WorkspaceOnboarding::query()->firstOrCreate(['workspace_id' => $test->ws->id], ['business_type' => 'services']);

        return Lead::query()->create(['workspace_id' => $test->ws->id, 'pipeline_id' => Pipelines::default($test->ws->id)->id, 'contact_id' => $test->contact->id, 'stage' => $stage,
            'origin' => 'whatsapp', 'service' => 'Pintura', 'value_ws' => '900000.00', 'score' => 20, 'temperature' => 'cold', 'score_reasons' => []]);
    });
}

/** La persona escribe por ese canal. */
function qfuWrites($test, string $channel): void
{
    qfuIn($test, function () use ($test, $channel) {
        $account = ChannelAccount::query()->firstOrCreate(['workspace_id' => $test->ws->id, 'channel' => $channel], ['provider' => 'meta_cloud', 'display_name' => $channel, 'status' => 'active']);
        Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'last_inbound_at' => now()]);
    });
}

it('una cotización mandada por el chat, sin lead: el seguimiento sale solo, con su enlace, su número y hasta cuándo vale', function () {
    qfuFlow($this);
    $quote = sqtSent($this, ['valid_days' => 20]);
    expect(qfuRuns($this))->toHaveCount(1)->and(qfuTold($this))->toBe([]);

    qfuDays($this, 2);
    expect(qfuTold($this))->toHaveCount(1);
    $vars = qfuTold($this)[0]->context['cotizacion'];
    expect($vars)->toBe(['servicio' => 'Pintar la casa', 'valor' => '1200000.00', 'moneda' => 'COP', 'numero' => (string) $quote->number,
        'enlace' => $vars['enlace'], 'vence' => '1 de febrero', 'rango' => $vars['rango']])
        // Un mensaje escrito para el cotizador («está entre {{ cotizacion.rango }}») también sirve para esta: no queda en blanco (0.93.0).
        ->and($vars['rango'])->toContain('1.200.000')
        ->and($vars['enlace'])->toContain('/cotizacion/'.strtoupper($quote->id));

    // Cambió el valor y le dieron más tiempo: el siguiente mensaje lleva lo de hoy.
    $quote = sqtChange($this, $quote, ['title' => 'Pintar la casa y el garaje', 'lines' => [['name' => 'Todo', 'quantity' => '1', 'price' => '1500000']]]);
    sqtDo($this, fn (QuoteDesk $d) => $d->sent(sqtNow($this, $quote), 'whatsapp', $this->owner->id));
    qfuDays($this, 3);
    expect(qfuTold($this))->toHaveCount(2)
        ->and(qfuTold($this)[1]->context['cotizacion'])->toMatchArray(['servicio' => 'Pintar la casa y el garaje', 'valor' => '1500000.00'])
        ->and(qfuRuns($this))->toHaveCount(1);
});

it('dos cotizaciones de la misma persona tienen cada una su seguimiento; mandar otra vez la misma no empieza otro', function () {
    qfuFlow($this);
    $first = sqtSent($this);
    $this->travel(1)->days();
    $second = sqtSent($this, ['title' => 'Pintar la finca']);
    sqtDo($this, fn (QuoteDesk $d) => $d->sent(sqtNow($this, $first), 'whatsapp', $this->owner->id));
    expect(qfuRuns($this))->toHaveCount(2);

    // Aceptar la primera no detiene el seguimiento de la otra.
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($first, QuoteAcceptance::contact($first->version, [], 'Ana Ruiz')));
    [$one, $two] = qfuRuns($this);
    expect($one->isLive())->toBeFalse()->and($two->isLive())->toBeTrue();
    qfuDays($this, 2);
    expect(qfuTold($this))->toHaveCount(1)->and(qfuTold($this)[0]->context['cotizacion']['servicio'])->toBe('Pintar la finca')
        ->and($second->id)->not->toBe($first->id);
});

it('termina en el momento cuando la persona contesta o el negocio la retira', function (Closure $do, string $reason) {
    qfuFlow($this);
    $quote = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $do($d, $quote));
    $run = qfuRuns($this)[0];
    expect($run->isLive())->toBeFalse()->and($run->exit_reason)->toBe($reason);
    qfuDays($this, 2);
    qfuDays($this, 8);
    expect(qfuTold($this))->toBe([])->and(qfuIn($this, fn () => LeadTask::query()->count()))->toBe(0);
})->with([
    // La meta es la venta: que la acepte cuenta, también sin un lead que ganar.
    'la acepta' => [fn (QuoteDesk $d, SalesQuote $q) => $d->accept($q, QuoteAcceptance::contact($q->version, [], 'Ana Ruiz')), 'goal_reached'],
    'dice que no' => [fn (QuoteDesk $d, SalesQuote $q) => $d->decline($q, 'contact', 'price'), TriggerQuote::REASON],
    'el negocio la retira' => [fn (QuoteDesk $d, SalesQuote $q) => $d->cancel($q), TriggerQuote::REASON],
]);

it('una que venció ya no se persigue', function () {
    qfuFlow($this);
    sqtSent($this, ['valid_days' => 1]);
    qfuDays($this, 2);
    expect(qfuTold($this))->toBe([])->and(qfuRuns($this)[0]->exit_reason)->toBe(TriggerQuote::REASON);
});

it('si la persona escribe por cualquier canal, no se le insiste: la atiende quien vende', function (string $channel) {
    qfuFlow($this);
    sqtSent($this);
    $this->travel(1)->hours();
    qfuWrites($this, $channel);
    qfuDays($this, 2);
    expect(qfuTold($this))->toBe([])->and(qfuRuns($this)[0]->exit_reason)->toBe(TriggerQuote::REASON);
})->with(['web', 'instagram', 'whatsapp']);

it('la ganaron o la perdieron en el embudo: tampoco se le insiste', function () {
    qfuFlow($this);
    $lead = qfuLead($this);
    sqtSent($this, [], null, ['lead' => $lead]);
    qfuIn($this, fn () => app(ChangeLeadStage::class)->handle($this->ws, $lead->refresh(), 'lost', 'user', lostReason: 'precio'));
    qfuDays($this, 2);
    expect(qfuTold($this))->toBe([])->and(qfuRuns($this)[0]->isLive())->toBeFalse();
});

it('un mensaje que ya estaba en la fila no sale si la aceptó mientras tanto', function () {
    qfuFlow($this);
    $quote = sqtSent($this);
    qfuDays($this, 2);
    $sent = qfuTold($this)[0];
    $row = qfuIn($this, fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'marketing',
        'source_type' => 'flow', 'source_id' => $sent->sourceId, 'flow_id' => $sent->flowId, 'idempotency_key' => $sent->idempotencyKey, 'status' => 'queued']));
    expect(qfuIn($this, fn () => RunOver::silencesMessage($row)))->toBeNull();
    sqtDo($this, fn (QuoteDesk $d) => $d->accept(sqtNow($this, $quote), QuoteAcceptance::contact($quote->version, [], 'Ana Ruiz')));
    expect(qfuIn($this, fn () => RunOver::silencesMessage($row)))->toBe(TriggerQuote::REASON);
});

it('la última es una llamada para quien la mandó, que no tiene lead', function () {
    qfuFlow($this);
    $seller = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $quote = sqtDraft($this, ['valid_days' => 30]);
    sqtDo($this, fn (QuoteDesk $d) => $d->sent($quote, 'whatsapp', $seller->id));
    foreach ([2, 3, 5] as $days) {
        qfuDays($this, $days);
    }
    $task = qfuIn($this, fn () => LeadTask::query()->sole());
    expect($task->owner_id)->toBe($seller->id)->and($task->kind)->toBe('call')->and($task->lead_id)->toBeNull()
        ->and(array_map(fn ($m) => $m->channel->value, qfuTold($this)))->toBe(['whatsapp', 'email', 'whatsapp']);
});

it('si la etapa ya había empezado el seguimiento, sigue el de la cotización que le mandó', function () {
    qfuFlow($this);
    $lead = qfuLead($this);
    qfuIn($this, fn () => app(ChangeLeadStage::class)->handle($this->ws, $lead, 'proposal', 'user'));
    expect(qfuRuns($this))->toHaveCount(1);
    $this->travel(1)->days();
    sqtSent($this, [], null, ['lead' => $lead->refresh()]);
    [$stage, $quote] = qfuRuns($this);
    expect($stage->isLive())->toBeFalse()->and($stage->exit_reason)->toBe('replaced')->and($quote->isLive())->toBeTrue()
        ->and($quote->context['props']['source'])->toBe('document');
    qfuDays($this, 2);
    expect(qfuTold($this))->toHaveCount(1)->and(qfuTold($this)[0]->context['cotizacion'])->toHaveKey('enlace');
});

it('una propia que espera la respuesta para escribir de eso sí sigue, y ninguna otra se detiene porque la persona escribió', function () {
    qfuOwn($this, 'quote.sent', [['id' => 'we', 'type' => 'wait_event', 'config' => ['event' => 'quote.accepted', 'timeout' => ['value' => 9, 'unit' => 'days'], 'filters' => []]], qfuSend()]);
    $quote = sqtSent($this);
    qfuWrites($this, 'web');
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($quote, QuoteAcceptance::contact($quote->version, [], 'Ana Ruiz')));
    expect(qfuTold($this))->toHaveCount(1);

    $this->fake->dispatched = [];
    qfuOwn($this, 'quote.sent', [qfuWait(), qfuSend()], 'once');
    $other = sqtSent($this, ['title' => 'Pintar la finca']);
    $this->travel(1)->hours();
    qfuWrites($this, 'instagram');
    qfuDays($this, 2);
    expect(qfuTold($this))->toHaveCount(1)->and(qfuTold($this)[0]->context['cotizacion']['numero'])->toBe((string) $other->number);
});

it('la que empieza cuando la acepta trae los mismos datos, y sigue aunque ya esté cerrada', function () {
    qfuOwn($this, 'quote.accepted', [qfuWait(1), qfuSend()]);
    $quote = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($quote, QuoteAcceptance::contact($quote->version, [], 'Ana Ruiz')));
    qfuDays($this, 1);
    expect(qfuTold($this))->toHaveCount(1)
        ->and(qfuTold($this)[0]->context['cotizacion'])->toMatchArray(['servicio' => 'Pintar la casa', 'numero' => (string) $quote->number]);
});
