<?php

declare(strict_types=1);

use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Intelligence\Ai\Features\Classifiers\ClassifyInboundMessage;
use App\Domain\Messaging\Comments\AnswerCommentJob;
use App\Support\Queue\FairRedisQueue;
use App\Support\Queue\FairShare;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
 * Reparto justo de las colas entre negocios (0.72.0, docs/rendimiento.md §9): contra Redis de verdad. Cada negocio tiene
 * un cupo en la cola; lo demás suyo espera aparte y entra a medida que terminan los suyos.
 */

final class FairProbeJob implements ShouldQueue, WorkspaceAware
{
    use Queueable;

    public function __construct(public readonly string $ws, public readonly string $label) {}

    public function workspaceId(): string
    {
        return $this->ws;
    }

    public function handle(): void {}
}

final class FairPlainJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $label) {}

    public function handle(): void {}
}

beforeEach(function () {
    $this->queue = 'test-fair-'.Str::lower(Str::random(8));
    config(['igr-queues.fair.enabled' => true, 'igr-queues.fair.window' => 2, 'igr-queues.fair.windows' => []]);
    $this->fair = Queue::connection('redis');
    /** Mete N trabajos de un negocio (`a1`, `a2`…). */
    $this->put = function (string $ws, int $n, string $prefix, int $from = 1): void {
        for ($i = $from; $i < $from + $n; $i++) {
            $this->fair->push(new FairProbeJob($ws, $prefix.$i), '', $this->queue);
        }
    };
    /** Toma el siguiente trabajo y dice cuál es (sin terminarlo). */
    $this->take = fn () => $this->fair->pop($this->queue);
    $this->label = fn ($job): ?string => $job === null ? null : unserialize($job->payload()['data']['command'])->label;
});

afterEach(function () {
    Carbon::setTestNow();
    $this->fair->clear($this->queue);
    expect(Redis::connection('default')->keys('queues:'.$this->queue.'*'))->toBe([]);
});

it('la ráfaga de un negocio no hace esperar a los demás', function () {
    ($this->put)('ws_a', 6, 'a');
    ($this->put)('ws_b', 1, 'b');

    $order = [];
    while ($job = ($this->take)()) {
        $order[] = ($this->label)($job);
        $job->delete();
    }

    // Antes: b1 al final, después de los seis de `a`. Con un cupo de dos, va de tercero; y nada se pierde ni se repite.
    expect($order)->toBe(['a1', 'a2', 'b1', 'a3', 'a4', 'a5', 'a6']);
});

it('un negocio solo sigue usando todo su cupo y conserva el orden', function () {
    ($this->put)('ws_a', 5, 'a');

    expect($this->fair->readyNow($this->queue))->toBe(2)
        ->and($this->fair->waitingSize($this->queue))->toBe(3)
        ->and($this->fair->size($this->queue))->toBe(5);

    $first = ($this->take)();
    $second = ($this->take)();
    expect([($this->label)($first), ($this->label)($second)])->toBe(['a1', 'a2'])
        ->and(($this->take)())->toBeNull(); // el cupo está ocupado por dos que corren

    $first->delete();
    expect(($this->label)(($this->take)()))->toBe('a3');
});

it('lo que se aplaza suelta el cupo y lo vuelve a pedir cuando le llega la hora', function () {
    ($this->put)('ws_a', 3, 'a');
    $job = ($this->take)();
    $job->release(60);

    // Entró a3 en su lugar.
    expect(($this->label)(($this->take)()))->toBe('a2')
        ->and(($this->label)(($this->take)()))->toBe('a3')
        ->and(($this->take)())->toBeNull();

    // Le llegó la hora con el cupo ocupado: espera su turno, no se pierde.
    Carbon::setTestNow(now()->addSeconds(61));
    expect(($this->take)())->toBeNull()
        ->and($this->fair->waitingSize($this->queue))->toBe(1);
});

it('los aplazados que se vencen a la vez también se reparten', function () {
    foreach (range(1, 5) as $i) {
        $this->fair->later(30, new FairProbeJob('ws_a', 'a'.$i), '', $this->queue);
    }
    Carbon::setTestNow(now()->addSeconds(31));
    $first = ($this->take)();
    ($this->put)('ws_b', 1, 'b');
    $first->delete();

    $seen = [];
    while ($job = ($this->take)()) {
        $seen[] = ($this->label)($job);
        $job->delete();
    }
    expect($seen[1])->toBe('b1')->and($seen)->toHaveCount(5);
});

it('un trabajo que el proceso soltó sin terminar vuelve a la cola una sola vez', function () {
    ($this->put)('ws_a', 3, 'a');
    $lost = ($this->take)();
    expect(($this->label)($lost))->toBe('a1');

    // El proceso murió: pasado retry_after, vuelve a la cola con su mismo cupo.
    Carbon::setTestNow(now()->addSeconds((int) config('queue.connections.redis.retry_after') + 5));
    $labels = [];
    while ($job = ($this->take)()) {
        $labels[] = ($this->label)($job);
        $job->delete();
    }
    sort($labels);
    expect($labels)->toBe(['a1', 'a2', 'a3']);
});

it('los trabajos sin negocio nunca esperan turno', function () {
    foreach (range(1, 5) as $i) {
        $this->fair->push(new FairPlainJob('p'.$i), '', $this->queue);
    }

    expect($this->fair->readyNow($this->queue))->toBe(5)->and($this->fair->waitingSize($this->queue))->toBe(0);
});

it('el repaso recupera un cupo perdido y hace entrar a los que esperan', function () {
    ($this->put)('ws_a', 4, 'a');
    // El servidor se apagó y Redis perdió lo que estaba en la cola, pero no los cupos ni los que esperan.
    Redis::connection('default')->del('queues:'.$this->queue, 'queues:'.$this->queue.':notify');
    expect(($this->take)())->toBeNull()
        ->and($this->fair->sweep($this->queue))->toBe(0); // todavía pueden estar corriendo

    Carbon::setTestNow(now()->addHour());
    expect($this->fair->sweep($this->queue))->toBe(2)
        ->and(($this->label)(($this->take)()))->toBe('a3');
});

it('vaciar la cola también suelta los cupos y a los que esperan', function () {
    ($this->put)('ws_a', 5, 'a');
    ($this->take)();

    expect($this->fair->clear($this->queue))->toBe(5)
        ->and($this->fair->size($this->queue))->toBe(0);
    ($this->put)('ws_a', 2, 'n');
    expect($this->fair->readyNow($this->queue))->toBe(2);
});

it('con el reparto apagado, el repaso deja entrar a todos', function () {
    ($this->put)('ws_a', 5, 'a');
    config(['igr-queues.fair.enabled' => false]);

    expect($this->fair->sweep($this->queue))->toBe(3)
        ->and($this->fair->readyNow($this->queue))->toBe(5)
        ->and($this->fair->waitingSize($this->queue))->toBe(0);

    ($this->put)('ws_a', 4, 'c');
    expect($this->fair->readyNow($this->queue))->toBe(9);
});

it('igr:queue:sweep repasa las colas de Horizon', function () {
    config(['horizon.defaults' => ['x' => ['connection' => 'redis', 'queue' => [$this->queue]]]]);
    ($this->put)('ws_a', 3, 'a');
    config(['igr-queues.fair.enabled' => false]);

    $this->artisan('igr:queue:sweep')->expectsOutputToContain('Entraron 1')->assertExitCode(0);
    expect($this->fair->readyNow($this->queue))->toBe(3);
});

it('sabe de qué negocio es un trabajo y un oyente en cola', function () {
    $listener = new CallQueuedListener(ClassifyInboundMessage::class, 'handle', [(object) ['workspaceId' => 'ws_oyente']]);

    expect(FairShare::workspaceOf(new FairProbeJob('ws_1', 'x')))->toBe('ws_1')
        ->and(FairShare::workspaceOf($listener))->toBe('ws_oyente')
        ->and(FairShare::workspaceOf(new FairPlainJob('x')))->toBeNull()
        ->and(FairShare::workspaceOf('App\Algo@handle'))->toBeNull();
});

it('la IA del chat va por su propia cola y siempre deja procesos para otros negocios', function () {
    expect((new RunConversationAgent('ws', 'c', 'm'))->queue)->toBe('ai:live')
        ->and((new AnswerCommentJob('ws', 'c'))->queue)->toBe('ai:live')
        ->and((new ReflectionClass(ClassifyInboundMessage::class))->getDefaultProperties()['queue'])->toBe('ai:live');

    $fresh = require base_path('config/igr-queues.php');
    config(['igr-queues' => $fresh]);
    foreach (['ai:live', 'ai', 'analytics'] as $queue) {
        expect(FairShare::window($queue))->toBeGreaterThan(0);
    }
    expect(Queue::connection('redis-live'))->toBeInstanceOf(FairRedisQueue::class)
        ->and(Queue::connection('redis-long'))->toBeInstanceOf(FairRedisQueue::class);
});
