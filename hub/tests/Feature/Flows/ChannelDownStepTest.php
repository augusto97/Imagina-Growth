<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Un paso que envía con el canal caído (0.77.0, modulos.md M09): espera y vuelve a intentar hasta un día. Antes seguía como si
 * nada por «falló» y la persona nunca recibía el mensaje. Si el canal lo quitó una persona, no espera.
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota')); // jueves
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->wa = ($this->in)(fn () => ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail());
    $this->fake = FakeMessageDispatcher::install()->respondWith(fn () => $this->wa->refresh()->acceptsSends() ? null : DispatchResult::denied('channel_unavailable'));
    $id = strtoupper((string) Str::ulid());
    DB::table('templates')->insert(['id' => $id, 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => 'Gracias', 'category' => 'marketing', 'status' => 'ready',
        'wa_template_id' => $this->approvedWaTemplate('gracias'), 'created_at' => now(), 'updated_at' => now()]);
    ($this->in)(function () use ($id) {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Gracias', 'trigger' => ['type' => 'event', 'event' => 'order.paid'], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w1', 'type' => 'send_whatsapp', 'config' => ['template_id' => 'tpl_'.$id, 'kind' => 'marketing']]],
                'edges' => [['from' => 'trigger', 'to' => 'w1']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);
    });
    $this->start = function (): FlowRun {
        $this->flowEvent('order.paid', ['order_id' => '1', 'total' => '100000.00', 'currency' => 'COP']);

        return ($this->in)(fn () => FlowRun::query()->sole());
    };
    $this->outcome = fn (FlowRun $run) => ($this->in)(fn () => FlowRunStep::query()->where('run_id', $run->id)->where('node_id', 'w1')->orderByDesc('id')->first()?->outcome);
});

it('con el canal caído espera y lo manda una vez cuando vuelve', function () {
    $this->wa->forceFill(['status' => 'disconnected'])->save(); // Meta lo desconectó: nadie lo quitó
    $run = ($this->start)();
    expect($run->status)->toBe('waiting')->and(($this->outcome)($run))->toBe('deferred');
    $this->travel(31)->minutes();
    $this->artisan('igr:flows:tick')->assertSuccessful();
    expect($run->refresh()->status)->toBe('waiting')->and($this->fake->dispatched)->toBe([]);

    $this->wa->forceFill(['status' => 'active'])->save();
    $this->travel(31)->minutes();
    $this->artisan('igr:flows:tick')->assertSuccessful();
    expect($run->refresh()->status)->not->toBe('waiting')->and($this->fake->dispatched)->toHaveCount(1)->and(($this->outcome)($run))->toBe('sent');
});

it('al día deja de esperar y sigue como antes', function () {
    $this->wa->forceFill(['status' => 'error'])->save();
    $run = ($this->start)();
    foreach (range(1, 3) as $_) {
        $this->travel(12)->hours();
        $this->artisan('igr:flows:tick')->assertSuccessful();
    }
    expect($run->refresh()->status)->not->toBe('waiting')->and(($this->outcome)($run))->toBe('denied')->and($this->fake->dispatched)->toBe([]);
});

it('si una persona lo puso en pausa o lo quitó, no espera', function (array $state) {
    $this->wa->forceFill($state)->save();
    $run = ($this->start)();
    expect($run->status)->not->toBe('waiting')->and(($this->outcome)($run))->toBe('denied');
})->with(['en pausa' => [['status' => 'paused']], 'quitado' => fn () => ['status' => 'disconnected', 'removed_at' => now()]]);
