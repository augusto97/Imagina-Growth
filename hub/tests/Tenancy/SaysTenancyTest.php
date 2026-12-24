<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Says\Events\SaysRead;
use App\Domain\Inbox\Says\Jobs\ReadSaysJob;
use App\Domain\Inbox\Says\Models\MessageCondition;
use App\Domain\Inbox\Says\PhraseList;
use App\Domain\Inbox\Says\SaysReads;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Inbox\Support\SaysFixtures;

uses(SaysFixtures::class);

/*
 * «Si el cliente dice…» (0.93.0, docs/diseno/reglas-y-ritmo.md §3, hub/CLAUDE.md §4): las ideas de un negocio no leen los mensajes de otro, ni
 * empiezan sus automatizaciones, ni se prueban con sus chats.
 */
beforeEach(function () {
    foreach (['a' => self::REFUND, 'b' => self::WHOLESALE] as $k => $idea) {
        $this->setUpSays();
        $this->useIdeas([$idea]);
        $this->{$k} = ['owner' => $this->owner, 'ws' => $this->ws, 'api' => $this->api, 'chat' => $this->chatWith($k === 'a' ? 'Ana' : 'Beto')];
    }
    // Lo que se hace desde aquí (`$this->in`, `says`…) es en B, el último; `inA` corre en A.
    $this->inA = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->a['ws'], $fn);
});

it('cada mensaje se pregunta solo con las ideas de su negocio', function () {
    $lists = app(PhraseList::class);
    expect(array_values($lists->inUse($this->a['ws']->id)))->toBe([self::REFUND])->and(array_values($lists->inUse($this->b['ws']->id)))->toBe([self::WHOLESALE]);

    $this->aiHears('devuélvanme la plata');
    $message = $this->says($this->b['chat'], 'devuélvanme la plata');
    expect($this->asked())->toHaveCount(1)->and($this->asked()[0])->toContain(self::WHOLESALE)->not->toContain(self::REFUND)
        ->and(DB::table('message_condition_reads')->pluck('workspace_id')->all())->toBe([$this->b['ws']->id])
        ->and(SaysReads::rows($this->a['ws']->id, [$message->id]))->toBe([]);
    ($this->inA)(fn () => expect(MessageCondition::query()->pluck('phrase')->all())->toBe([self::REFUND])->and(MessageCondition::query()->sole()->hits)->toBe(0));
});

it('un trabajo con el chat de otro negocio no lee nada, y un aviso cruzado no empieza nada', function () {
    $message = $this->says($this->b['chat'], 'compro por docenas');
    $this->ai->requests = [];
    dispatch_sync(new ReadSaysJob($this->a['ws']->id, $this->b['chat']->id, $message->id));
    expect($this->asked())->toBe([]);

    $flow = ($this->inA)(function (): Flow {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'De A', 'trigger' => ['type' => 'says', 'phrase' => self::REFUND], 'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []],
            ['id' => 'w', 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => 2, 'unit' => 'hours']]]], 'edges' => [['from' => 'trigger', 'to' => 'w']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow;
    });
    event(new SaysRead($this->b['ws']->id, $this->b['chat']->id, $this->b['chat']->contact_id, $message->id, [self::key(self::REFUND) => [$message->id, 0, 5]]));
    event(new SaysRead($this->a['ws']->id, $this->b['chat']->id, $this->b['chat']->contact_id, $message->id, [self::key(self::REFUND) => [$message->id, 0, 5]]));
    expect(DB::table('flow_runs')->where('flow_id', $flow->id)->count())->toBe(0);
});

it('se prueba con los chats propios, y ni la prueba ni las ideas se ven desde otro negocio', function () {
    foreach (['a', 'b'] as $k) {
        $this->ws = $this->{$k}['ws'];
        $this->says($this->{$k}['chat'], $k === 'a' ? 'devuélvanme la plata del pedido' : 'compro por docenas', tell: false);
    }
    $this->ai->replyJson(['dice' => []]);
    $this->ai->requests = [];
    $id = $this->actingAs($this->a['owner'])->postJson("{$this->a['api']}/says/trials", ['phrase' => self::REFUND])->assertCreated()->json('id');
    expect($this->asked())->toHaveCount(1)->and($this->asked()[0])->toContain('devuélvanme la plata del pedido')->not->toContain('compro por docenas');

    $this->actingAs($this->b['owner'])->getJson("{$this->b['api']}/says/trials/{$id}")->assertNotFound();
    $this->actingAs($this->b['owner'])->getJson("{$this->a['api']}/says/trials/{$id}")->assertNotFound();
    $this->actingAs($this->b['owner'])->getJson("{$this->a['api']}/says")->assertNotFound();
    expect($this->actingAs($this->b['owner'])->getJson("{$this->b['api']}/says")->assertOk()->json('ideas.*.phrase'))->toBe([self::WHOLESALE]);
});
