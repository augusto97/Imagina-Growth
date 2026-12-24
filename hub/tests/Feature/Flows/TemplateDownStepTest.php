<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Notices\Models\Notice;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Meta pausa o rechaza la plantilla de una automatización activa (0.84.0, modulos.md M09), con el despachador real. Antes a quien
 * entraba en ese rato no le llegaba nada, ni cuando Meta la reactivaba, y nadie se enteraba: seguía «Activa», sin una marca.
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    Queue::fake([SendMessageJob::class]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota')); // jueves
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->meta = ($this->in)(fn () => WaTemplate::query()->findOrFail($this->approvedWaTemplate('gracias')));
    $this->meta->forceFill(['components' => [['type' => 'BODY', 'text' => 'Gracias por tu compra. Aquí estamos para ayudarte.']]])->save();
    $this->template = strtoupper((string) Str::ulid());
    DB::table('templates')->insert(['id' => $this->template, 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => 'Gracias por tu compra', 'category' => 'marketing', 'status' => 'ready',
        'wa_template_id' => $this->meta->id, 'created_at' => now(), 'updated_at' => now()]);
    /** @param list<array<string, mixed>> $extra más pasos y por dónde se llega a ellos */
    $this->live = fn (string $name = 'Gracias', array $extra = [], array $edges = []): Flow => ($this->in)(function () use ($name, $extra, $edges): Flow {
        $flow = app(SaveFlow::class)->handle(null, ['name' => $name, 'trigger' => ['type' => 'event', 'event' => 'order.paid'], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w1', 'type' => 'send_whatsapp', 'config' => ['template_id' => 'tpl_'.$this->template, 'kind' => 'marketing']], ...$extra],
                'edges' => [['from' => 'trigger', 'to' => 'w1'], ...$edges]]])['flow'];
        app(PublishFlow::class)->handle($flow);

        return app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);
    });
    $this->buy = function (string $order = '1'): FlowRun {
        $this->flowEvent('order.paid', ['order_id' => $order, 'total' => '100000.00', 'currency' => 'COP']);

        return ($this->in)(fn () => FlowRun::query()->orderByDesc('id')->firstOrFail());
    };
    $this->step = fn (FlowRun $run) => ($this->in)(fn () => FlowRunStep::query()->where('run_id', $run->id)->where('node_id', 'w1')->orderByDesc('id')->first());
    $this->sent = fn (string $channel = 'whatsapp'): int => ($this->in)(fn () => Message::query()->where('channel', $channel)->count());
    $this->tick = function (int $minutes): void {
        $this->travel($minutes)->minutes();
        $this->artisan('igr:flows:tick')->assertSuccessful();
    };
    $this->notices = fn () => ($this->in)(fn () => Notice::query()->where('kind', 'flow.template_down')->orderBy('id')->get());
    $this->row = fn (string $name = 'Gracias') => collect($this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('data'))->firstWhere('name', $name);
});

it('mientras Meta la tiene en pausa el mensaje espera, y sale una sola vez cuando la reactiva', function (string $status) {
    ($this->live)();
    $this->meta->update(['status' => $status]);
    $run = ($this->buy)();
    expect($run->status)->toBe('waiting')->and(($this->step)($run)->outcome)->toBe('deferred')
        ->and(($this->step)($run)->details['reason'])->toBe('template_problem')->and(($this->sent)())->toBe(0);
    ($this->tick)(31);
    ($this->tick)(180);
    expect($run->refresh()->status)->toBe('waiting')->and(($this->sent)())->toBe(0);

    $this->meta->update(['status' => 'APPROVED']);
    ($this->tick)(31);
    expect($run->refresh()->status)->toBe('completed')->and(($this->step)($run)->outcome)->toBe('sent')->and(($this->sent)())->toBe(1);
})->with(['en pausa' => 'PAUSED', 'rechazada' => 'REJECTED', 'desactivada' => 'DISABLED', 'otra vez en revisión' => 'PENDING']);

it('también si el paso guarda la plantilla por su clave de la biblioteca', function () {
    DB::table('templates')->where('id', $this->template)->update(['library_key' => 'wa_gracias', 'status' => 'draft']);
    ($this->in)(function () {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Gracias', 'trigger' => ['type' => 'event', 'event' => 'order.paid'], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w1', 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_gracias', 'kind' => 'marketing']]],
                'edges' => [['from' => 'trigger', 'to' => 'w1']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);
    });
    $this->meta->update(['status' => 'PAUSED']);
    $run = ($this->buy)();
    expect($run->status)->toBe('waiting')->and(($this->row)()['health'])->toMatchArray(['state' => 'stopped', 'cause' => 'template']);
    $this->meta->update(['status' => 'APPROVED']);
    ($this->tick)(31);
    expect($run->refresh()->status)->toBe('completed')->and(($this->sent)())->toBe(1)->and(($this->row)()['health']['cause'])->toBeNull();
});

it('al día deja de esperar: un mensaje de anteayer ya no sirve', function () {
    ($this->live)();
    $this->meta->update(['status' => 'PAUSED']);
    $run = ($this->buy)();
    foreach (range(1, 3) as $_) {
        ($this->tick)(720);
    }
    expect($run->refresh()->status)->toBe('completed')->and(($this->step)($run)->outcome)->toBe('denied')->and(($this->sent)())->toBe(0);
});

it('si el paso tiene por dónde seguir cuando falla, sigue por ahí de una vez', function () {
    ($this->live)('Gracias', [['id' => 'm1', 'type' => 'send_email', 'config' => ['template_key' => 'welcome_1', 'kind' => 'marketing']]], [['from' => 'w1', 'to' => 'm1', 'branch' => 'failed']]);
    $this->meta->update(['status' => 'PAUSED']);
    $run = ($this->buy)();
    expect($run->status)->toBe('completed')->and(($this->step)($run)->outcome)->toBe('denied')->and(($this->sent)('email'))->toBe(1);
});

it('avisa una sola vez a dueños y administradores, y a nadie si ninguna automatización activa la usa', function () {
    $admin = $this->userWith2fa();
    $agent = $this->userWith2fa();
    $this->ws->users()->attach($admin->id, ['role' => 'admin']);
    $this->ws->users()->attach($agent->id, ['role' => 'agent']);
    $this->meta->update(['status' => 'PAUSED']);
    expect(($this->notices)())->toHaveCount(0); // nadie la usa todavía
    $this->meta->update(['status' => 'APPROVED']);

    $flow = ($this->live)();
    $this->meta->update(['status' => 'PENDING']);
    expect(($this->notices)())->toHaveCount(0); // una revisión de minutos no es una falla
    $this->meta->update(['status' => 'PAUSED']);
    $this->meta->update(['status' => 'PAUSED', 'quality' => 'RED']);
    $notices = ($this->notices)();
    expect($notices->pluck('user_id')->all())->toEqualCanonicalizing([$this->owner->id, $admin->id])
        ->and($notices[0]->title)->toBe('Meta pausó un mensaje de «Gracias»')
        ->and($notices[0]->body)->toContain('Gracias por tu compra')->toContain('esperan hasta un día')
        ->and($notices[0]->url)->toEndWith('/flujos/'.$flow->publicId());
});

it('la lista la marca con el motivo y la plantilla que lo arregla, y deja de marcarla cuando ya sale', function () {
    ($this->live)();
    expect(($this->row)()['health']['cause'])->toBeNull();
    $this->meta->update(['status' => 'PAUSED']);
    expect(($this->row)()['health'])->toMatchArray(['state' => 'stopped', 'cause' => 'template', 'action' => ['label' => 'Ver el mensaje', 'path' => 'plantillas/tpl_'.$this->template]])
        ->and(($this->row)()['health']['message'])->toContain('Meta pausó la plantilla «Gracias por tu compra»');
    // Un borrador o una en pausa no está enviando: no tiene estado.
    ($this->in)(fn () => Flow::query()->update(['status' => 'paused']));
    expect(($this->row)()['health'])->toBeNull();
    ($this->in)(fn () => Flow::query()->update(['status' => 'active']));
    $this->meta->update(['status' => 'APPROVED']);
    expect(($this->row)()['health']['cause'])->toBeNull();
});
