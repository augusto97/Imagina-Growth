<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\EnterFlow;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Actions\StartTestRun;
use App\Domain\Flows\Brief\FlowBriefSource;
use App\Domain\Flows\Engine\FlowEngine;
use App\Domain\Flows\Health\FlowHealth;
use App\Domain\Flows\Jobs\AdvanceFlowRun;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Inbox\Says\Jobs\ReadSaysJob;
use App\Domain\Inbox\Says\PhraseList;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Inbox\Support\SaysFixtures;

uses(SaysFixtures::class);

/*
 * «Si el cliente dice…» en las automatizaciones (0.93.0, docs/diseno/reglas-y-ritmo.md §3): empieza cuando una persona dice la idea y se pregunta en
 * una condición. Lo que se cuida: una entrada por lo mismo, nada escrito por la persona se copia al recorrido, y sin IA el recorrido sigue por «no».
 */

beforeEach(fn () => $this->setUpSays());

/** @return array<string, mixed> */
function sfwGraph(array $nodes, array $edges = []): array
{
    $ids = ['trigger', ...array_column($nodes, 'id')];
    $chain = $edges !== [] ? $edges : array_map(fn (int $i): array => ['from' => $ids[$i], 'to' => $ids[$i + 1]], range(0, count($nodes) - 1));

    return ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ...$nodes], 'edges' => $chain];
}

function sfwWait(string $id): array
{
    return ['id' => $id, 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => 2, 'unit' => 'hours']]];
}

/** Una automatización encendida; sin pasos, una espera de dos horas. */
function sfwFlow($test, array $trigger, ?array $graph = null, array $attrs = [], bool $on = true): Flow
{
    $flow = ($test->in)(function () use ($trigger, $graph, $attrs, $on) {
        $flow = app(SaveFlow::class)->handle(null, $attrs + ['name' => 'Devoluciones', 'trigger' => $trigger, 'graph' => $graph ?? sfwGraph([sfwWait('w')])])['flow'];
        app(PublishFlow::class)->handle($flow);
        if ($on) {
            app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);
        }

        return $flow->refresh();
    });
    DB::table('message_conditions')->update(['checked_at' => now()]);
    $test->ai->requests = [];

    return $flow;
}

function sfwSays(string $phrase): array
{
    return ['type' => 'says', 'phrase' => $phrase];
}

/** ¿Lo dijo?: por «sí» espera en `yes` y por «no» en `no`. */
function sfwAsk(string $phrase): array
{
    return sfwGraph([['id' => 'c', 'type' => 'condition', 'config' => ['mode' => 'says', 'phrase' => $phrase]], sfwWait('yes'), sfwWait('no')],
        [['from' => 'trigger', 'to' => 'c'], ['from' => 'c', 'to' => 'yes', 'branch' => 'yes'], ['from' => 'c', 'to' => 'no', 'branch' => 'no']]);
}

/** @return list<array<string, mixed>> */
function sfwRuns($test, Flow $flow): array
{
    return ($test->in)(fn () => FlowRun::query()->where('flow_id', $flow->id)->orderBy('id')->get()->all());
}

/** @return array{node: string|null, details: array<string, mixed>} dónde va el recorrido y qué guardó la condición */
function sfwAt($test, Flow $flow): array
{
    return ($test->in)(function () use ($flow): array {
        $run = FlowRun::query()->where('flow_id', $flow->id)->orderByDesc('id')->firstOrFail();

        return ['node' => $run->current_node_id, 'details' => (array) FlowRunStep::query()->where('run_id', $run->id)->where('node_id', 'c')->orderByDesc('id')->first()?->details];
    });
}

it('empieza cuando alguien lo dice, una vez, y no copia lo que escribió', function () {
    $flow = sfwFlow($this, sfwSays(self::REFUND));
    expect($flow->reentry_policy)->toBe(['mode' => 'every_days', 'days' => 1]);
    $chat = $this->chatWith();
    $this->ai->replyJson(['dice' => []]);
    $this->says($chat, '¿Hasta qué hora abren?');
    expect(sfwRuns($this, $flow))->toBe([]);

    $this->travel(1)->hours();
    $this->aiHears('devuélvanme la plata');
    $message = $this->says($chat, 'Llegó roto, devuélvanme la plata');
    $runs = sfwRuns($this, $flow);
    expect($runs)->toHaveCount(1)->and($runs[0]->contact_id)->toBe($chat->contact_id)->and($runs[0]->trigger_key)->toBe('says:'.self::key(self::REFUND).':'.$message->id)
        ->and($runs[0]->context['props'])->toMatchArray(['conversation_id' => $chat->publicId(), 'channel' => 'whatsapp', 'message_id' => 'msg_'.$message->id])
        ->and(json_encode($runs[0]->context, JSON_UNESCAPED_UNICODE))->not->toContain('devuélvanme')
        ->and($runs[0]->context['said'][0])->toBe($message->id);

    // Lo repite más tarde ese día: es el mismo reclamo.
    $this->answers($chat, 'Ya lo revisamos.');
    $this->travel(3)->hours();
    $this->aiHears('quiero mi plata de vuelta');
    $this->says($chat, 'Hola? quiero mi plata de vuelta');
    expect(sfwRuns($this, $flow))->toHaveCount(1);
});

it('empieza aunque falle la cuenta de aciertos', function () {
    $flow = sfwFlow($this, sfwSays(self::REFUND));
    $chat = $this->chatWith();
    $this->aiHears('devuélvanme la plata');
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'update `message_conditions` set `hits`')) {
            throw new RuntimeException('La base está ocupada.');
        }
    });
    $this->says($chat, 'Llegó roto, devuélvanme la plata');

    expect(sfwRuns($this, $flow))->toHaveCount(1);
});

it('dos automatizaciones con la misma idea hacen una sola pregunta, y la pausada ninguna', function () {
    $a = sfwFlow($this, sfwSays(self::REFUND));
    $b = sfwFlow($this, sfwSays('Pide que le devuelvan el dinero.'));
    $this->aiHears('devuélvanme la plata');
    $this->says($this->chatWith(), 'devuélvanme la plata');
    expect($this->asked())->toHaveCount(1)->and(sfwRuns($this, $a))->toHaveCount(1)->and(sfwRuns($this, $b))->toHaveCount(1);

    ($this->in)(function () use ($a, $b): void {
        app(ChangeFlowStatus::class)->handle($a->refresh(), Flow::PAUSED);
        $b->refresh()->delete();
    });
    expect(app(PhraseList::class)->inUse($this->ws->id))->toBe([]);
    $this->ai->requests = [];
    $this->says($this->chatWith(), 'devuélvanme la plata');
    expect($this->asked())->toBe([])->and(sfwRuns($this, $a))->toHaveCount(1);
});

it('en «Quién va» se ve con qué frase entró cada persona, leída de su mensaje', function () {
    $flow = sfwFlow($this, sfwSays(self::REFUND));
    $chat = $this->chatWith();
    $this->aiHears('devuélvanme  la plata');
    $message = $this->says($chat, "Llegó roto.\nDevuélvanme  la plata, por favor");
    $runs = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/flows/{$flow->publicId()}/runs")->assertOk()->json('data');
    expect($runs()[0])->toMatchArray(['said' => 'Devuélvanme la plata']);

    // El mensaje ya no está: no queda una copia en el recorrido.
    ($this->in)(fn () => DB::table('messages')->where('id', $message->id)->delete());
    expect($runs()[0]['said'])->toBeNull();
    // Y la de una automatización que empieza por otra cosa no trae nada.
    $other = sfwFlow($this, ['type' => 'manual']);
    ($this->in)(fn () => app(EnterFlow::class)->handle($other, (string) $chat->contact_id, 'manual:1', ['trigger' => 'manual', 'props' => []]));
    expect($this->getJson("{$this->api}/flows/{$other->publicId()}/runs")->assertOk()->json('data.0.said'))->toBeNull();
});

it('la condición usa lo que dijo en el mensaje que empezó el recorrido, sin preguntar otra vez', function () {
    $flow = sfwFlow($this, sfwSays(self::REFUND), sfwAsk(self::WHOLESALE));
    $this->ai->replyJson(['dice' => [['cita' => 'devuélvanme la plata', 'idea' => 'f1'], ['cita' => 'compro por docenas', 'idea' => 'f2']]]);
    $message = $this->says($this->chatWith(), 'devuélvanme la plata, yo compro por docenas');

    expect($this->asked())->toHaveCount(1)->and(sfwAt($this, $flow))->toMatchArray(['node' => 'yes'])->and(sfwAt($this, $flow)['details']['said'][0])->toBe($message->id);
});

it('la condición de un recorrido que empezó por otra cosa mira lo último que escribió, y pregunta si nadie lo había preguntado', function () {
    Queue::fake([AdvanceFlowRun::class, ReadSaysJob::class]);
    $chat = $this->chatWith();
    $this->says($chat, 'Buenas, compro por docenas para mi negocio');
    $flow = sfwFlow($this, ['type' => 'manual'], sfwAsk(self::WHOLESALE));
    $this->travel(2)->days();
    $go = fn () => ($this->in)(fn () => app(FlowEngine::class)->advance(FlowRun::query()->where('flow_id', $flow->id)->sole()->id));
    ($this->in)(fn () => app(EnterFlow::class)->handle($flow, (string) $chat->contact_id, 'manual:1', ['trigger' => 'manual', 'props' => []]));
    $go();

    expect(sfwAt($this, $flow)['node'])->toBe('c');
    $job = Queue::pushed(ReadSaysJob::class)->last();
    expect($job->extra)->toBe([self::WHOLESALE]);
    $this->aiHears('compro por docenas');
    ($this->in)(fn () => app()->call([$job, 'handle']));
    $this->travel(8)->seconds();
    $go();
    expect(sfwAt($this, $flow)['node'])->toBe('yes');
});

it('si la IA no contesta, la condición sigue por «no» en dos minutos y se ve por qué', function () {
    Queue::fake([AdvanceFlowRun::class, ReadSaysJob::class]);
    $chat = $this->chatWith();
    $flow = sfwFlow($this, ['type' => 'manual'], sfwAsk(self::WHOLESALE));
    $this->says($chat, 'Compro por docenas');
    ($this->in)(fn () => app(EnterFlow::class)->handle($flow, (string) $chat->contact_id, 'manual:1', ['trigger' => 'manual', 'props' => []]));
    for ($i = 0; $i < 20 && ! in_array(sfwAt($this, $flow)['node'], ['yes', 'no'], true); $i++) {
        ($this->in)(fn () => app(FlowEngine::class)->advance(FlowRun::query()->where('flow_id', $flow->id)->sole()->id));
        $this->travel(8)->seconds();
    }

    expect($i)->toBeLessThanOrEqual(17)->and(sfwAt($this, $flow))->toMatchArray(['node' => 'no'])->and(sfwAt($this, $flow)['details'])->toMatchArray(['says' => 'late'])->not->toHaveKey('result');
});

it('sin IA la condición es «no» de una vez, y sin nada escrito también', function () {
    $flow = sfwFlow($this, ['type' => 'manual'], sfwAsk(self::WHOLESALE));
    $enter = function (string $contactId, string $key) use ($flow): array {
        ($this->in)(function () use ($flow, $contactId, $key): void {
            $run = app(EnterFlow::class)->handle($flow, $contactId, $key, ['trigger' => 'manual', 'props' => []]);
            app(FlowEngine::class)->advance($run->id);
        });

        return sfwAt($this, $flow);
    };
    $quiet = $this->chatWith('Rosa');
    expect($enter($quiet->contact_id, 'manual:1'))->toMatchArray(['node' => 'no'])->and(sfwAt($this, $flow)['details'])->toMatchArray(['says' => 'nothing']);

    $this->ai->enabled = false;
    $chat = $this->chatWith('Pedro');
    $this->says($chat, 'Compro por docenas');
    expect($enter($chat->contact_id, 'manual:2'))->toMatchArray(['node' => 'no'])->and(sfwAt($this, $flow)['details'])->toMatchArray(['says' => 'no_ai', 'ai_reason' => 'own_key']);
});

it('al probarla con un contacto pregunta ahí mismo por lo último que escribió', function () {
    $chat = $this->chatWith();
    $this->says($chat, 'Compro por docenas');
    $flow = sfwFlow($this, sfwSays(self::REFUND), sfwAsk(self::WHOLESALE), on: false);
    $this->aiHears('Compro por docenas');
    $result = ($this->in)(fn () => app(StartTestRun::class)->handle($flow, $this->owner, Contact::query()->find($chat->contact_id), null));

    expect(array_column($result['steps'], 'node_id'))->toContain('yes')->not->toContain('no');
    $step = fn (array $steps): array => collect($steps)->firstWhere('node_id', 'c')['details'];
    expect($step($result['steps']))->toMatchArray(['quote' => 'Compro por docenas'])->not->toHaveKey('said');

    // Si no lo dijo, la prueba también dice por qué siguió por «No».
    $other = $this->chatWith('Rosa');
    $this->says($other, '¿A qué hora abren mañana?');
    $this->ai->replyJson(['dice' => []]);
    $no = ($this->in)(fn () => app(StartTestRun::class)->handle($flow, $this->owner, Contact::query()->find($other->contact_id), null));
    expect($step($no['steps']))->toMatchArray(['says' => 'no'])->and(array_column($no['steps'], 'node_id'))->toContain('no');
});

it('caben diez ideas por negocio, contando el reparto; la repetida no suma', function () {
    $this->useIdeas(array_map(fn (int $i): string => 'pregunta por el servicio número '.$i, range(1, 9)));
    sfwFlow($this, sfwSays('pregunta por el servicio número 3'));
    $tenth = sfwFlow($this, sfwSays('pregunta por el servicio número 10'));
    $over = sfwFlow($this, sfwSays('pregunta por el servicio número 11'), on: false);

    $turnOn = fn (Flow $f) => ($this->in)(fn () => app(ChangeFlowStatus::class)->handle($f->refresh(), Flow::ACTIVE));
    expect(fn () => $turnOn($over))->toThrow(InvalidFlow::class);
    $this->actingAs($this->owner)->postJson("{$this->api}/flows/{$over->publicId()}/activate")->assertUnprocessable()->assertSee('10 ideas');
    ($this->in)(fn () => app(ChangeFlowStatus::class)->handle($tenth->refresh(), Flow::PAUSED));
    $turnOn($over);
    expect($over->refresh()->status)->toBe(Flow::ACTIVE)->and(app(PhraseList::class)->inUse($this->ws->id))->toHaveCount(10);
});

it('dice qué le falta a la idea, en el comienzo y en la condición', function () {
    $flow = sfwFlow($this, sfwSays(self::REFUND), on: false);
    $check = fn (array $trigger, array $graph) => $this->actingAs($this->owner)->postJson("{$this->api}/flows/{$flow->publicId()}/check", ['trigger' => $trigger, 'graph' => $graph])->assertOk()->json('issues');

    expect($check(sfwSays('queja'), sfwGraph([sfwWait('w')]))['trigger'][0])->toContain('idea completa')
        ->and($check(sfwSays(self::REFUND), sfwAsk('dice por quién va a votar'))['c'][0])->toContain('ideas políticas')
        ->and($check(sfwSays(self::REFUND), sfwAsk('')))->toHaveKey('c')
        ->and($check(sfwSays(self::REFUND), sfwAsk(self::WHOLESALE)))->not->toHaveKeys(['c', 'trigger']);
});

it('si el contacto se une a otro el recorrido sigue con esa persona, y si se borran sus datos se borra lo que se leyó', function () {
    $flow = sfwFlow($this, sfwSays(self::REFUND), sfwAsk(self::WHOLESALE));
    $this->ai->replyJson(['dice' => [['cita' => 'devuélvanme la plata', 'idea' => 'f1']]]);
    $chat = $this->chatWith();
    $message = $this->says($chat, 'devuélvanme la plata');
    expect(sfwRuns($this, $flow))->toHaveCount(1)->and(DB::table('message_condition_reads')->count())->toBe(1);

    // Se unen dos perfiles: lo que se dijo sigue siendo de la misma persona, y el recorrido lo encuentra.
    $winner = $this->chatWith('Laura P.');
    ($this->in)(fn () => app(MergeContacts::class)->handle(Contact::query()->findOrFail($winner->contact_id), Contact::query()->findOrFail($chat->contact_id), 'manual'));
    expect(sfwRuns($this, $flow)[0]->contact_id)->toBe($winner->contact_id);

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, Contact::query()->findOrFail($winner->contact_id)));
    expect(DB::table('message_condition_reads')->where('message_id', $message->id)->exists())->toBeFalse();
});

it('sin IA la automatización dice que no entra nadie y dónde se arregla; si es una condición, que sigue por «No»', function () {
    $starts = sfwFlow($this, sfwSays(self::REFUND));
    $asks = sfwFlow($this, ['type' => 'manual'], sfwAsk(self::WHOLESALE));
    $plain = sfwFlow($this, ['type' => 'manual']);
    $health = fn (): array => ($this->in)(function () use ($starts, $asks, $plain): array {
        $flows = Flow::query()->whereKey([$starts->id, $asks->id, $plain->id])->get();

        return FlowHealth::of($this->ws->refresh(), $flows, FlowHealth::versions($flows));
    });
    expect($health()[$starts->id])->toMatchArray(['state' => 'waiting', 'cause' => null])->and($health()[$starts->id]['message'])->toContain('Todavía nadie lo ha dicho');

    $this->ai->enabled = false;
    $down = $health();
    expect($down[$starts->id])->toMatchArray(['state' => 'stopped', 'cause' => 'says', 'action' => ['label' => 'Conectar mi clave de IA', 'path' => 'ia']])
        ->and($down[$starts->id]['message'])->toBe('No entra nadie: la IA no está leyendo lo que escriben tus clientes. Falta conectar una clave de IA: puedes usar la de tu negocio.')
        ->and($down[$asks->id])->toMatchArray(['state' => 'review', 'cause' => 'says'])->and($down[$asks->id]['message'])->toContain('su condición «Si el cliente dice…» sigue por «No»')
        ->and($down[$plain->id]['cause'])->toBeNull();

    // En «Para hoy» es un solo punto, y lo que se arregla es la IA.
    $points = ($this->in)(fn () => app(FlowBriefSource::class)->points($this->ws, BriefContext::for($this->ws, WorkspaceRole::Owner, (string) $this->owner->id)));
    expect($points)->toHaveCount(1)->and($points[0]->key)->toBe('flow_stopped:ai');
});

it('si la IA dejó de contestar se ve, sin decir que paró', function () {
    $starts = sfwFlow($this, sfwSays(self::REFUND));
    DB::table('message_condition_reads')->insert(array_map(fn (int $i): array => ['message_id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'asked' => '[]', 'said' => '{}',
        'failed' => $i <= 4 ? 'provider' : null, 'created_at' => now()->subHours(2)], range(1, 6)));
    $health = ($this->in)(fn () => FlowHealth::single($this->ws, $starts));

    expect($health)->toMatchArray(['state' => 'review', 'cause' => 'says'])->and($health['message'])->toStartWith('La IA no contestó en 4 de los últimos 6 mensajes');
});

it('una idea delicada se dice en la automatización que la usa, con el paso donde está', function () {
    $flow = sfwFlow($this, sfwSays(self::REFUND), sfwAsk('cuenta que el examen le salió mal'));
    DB::table('message_conditions')->where('phrase_key', self::key('cuenta que el examen le salió mal'))->update(['blocked' => 'health']);
    $health = ($this->in)(fn () => FlowHealth::single($this->ws, $flow));

    expect($health)->toMatchArray(['state' => 'review', 'action' => ['label' => 'Cambiar la idea', 'path' => 'flujos/'.$flow->publicId().'?paso=c']])->and($health['message'])->toContain('la salud de una persona');
});
