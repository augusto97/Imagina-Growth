<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Jobs\AdvanceFlowRun;
use App\Domain\Flows\Jobs\ReviewWatchesJob;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\WaitingFlows;

uses(WaitingFlows::class);

/*
 * La fila de los disparadores es de todos los clientes y en un servidor pequeño la atiende un solo proceso (0.93.0): el negocio al que se le
 * juntaron cientos de chats entra por turnos, y los demás no esperan a que termine.
 */

/** Un negocio con esos chats sin responder y la automatización prendida con lo que ya estaba así. */
function turnsBusiness($test, Workspace $ws, int $chats): Workspace
{
    app(CurrentWorkspace::class)->run($ws, function () use ($test, $ws, $chats): void {
        $account = ChannelAccount::query()->firstOrCreate(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'whatsapp_cloud'], ['display_name' => 'Principal', 'status' => 'active'])->id;
        $people = array_map(fn (): string => strtoupper((string) Str::ulid()), range(1, $chats));
        $at = now()->subHours(3);
        foreach (array_chunk($people, 100) as $some) {
            DB::table('contacts')->insert(array_map(fn (string $id): array => ['id' => $id, 'workspace_id' => $ws->id, 'first_seen_at' => $at, 'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at], $some));
            DB::table('conversations')->insert(array_map(fn (string $id): array => ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'contact_id' => $id, 'channel_account_id' => $account, 'status' => 'open',
                'awaiting_since' => $at, 'last_inbound_at' => $at, 'last_message_at' => $at, 'created_at' => $at, 'updated_at' => $at], $some));
        }
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Nadie contesta', 'trigger' => $test->watchOf('chat_unanswered', 1, 'hours'), 'graph' => WaitingFlows::chain([$test->waitStep(9, 'days')])])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE, onlyNew: false);
    });

    return $ws;
}

function turnsIn(Workspace $ws): int
{
    return app(CurrentWorkspace::class)->run($ws, fn () => FlowRun::query()->count());
}

it('al que se le juntaron cientos entra por turnos y va al final de la fila: los demás no esperan', function () {
    $this->waitingWorld();
    Queue::fake([AdvanceFlowRun::class, ReviewWatchesJob::class]);
    $big = turnsBusiness($this, $this->ws, 460);
    [$one, $two] = [turnsBusiness($this, $this->workspaceFor($this->userWith2fa(), 'Peluquería'), 3), turnsBusiness($this, $this->workspaceFor($this->userWith2fa(), 'Taller'), 2)];
    ReviewWatchesJob::dispatch($big->id); // el más atrasado llegó primero
    $this->artisan('igr:flows:watch')->assertSuccessful();

    $seen = [];
    for ($i = 0; $i < 12 && ($job = Queue::pushed(ReviewWatchesJob::class)[$i] ?? null) !== null; $i++) {
        (new UniqueLock(Cache::store()))->release($job); // como hace la cola al empezar
        app(CurrentWorkspace::class)->run(Workspace::query()->findOrFail($job->workspaceId()), fn () => app()->call([$job, 'handle']));
        $seen[] = [match ($job->workspaceId()) {
            $big->id => 'grande', $one->id => 'uno', default => 'dos'
        }, turnsIn($big), turnsIn($one), turnsIn($two)];
    }

    // Un turno de 200, los otros dos negocios completos, y el grande sigue hasta terminar. Uno solo por negocio en la fila.
    $order = array_column($seen, 0);
    expect($seen[0])->toBe(['grande', 200, 0, 0])->and(array_slice($order, 1, 2))->toEqualCanonicalizing(['uno', 'dos'])->and($seen[2])->toBe([$order[2], 200, 3, 2])
        ->and(array_slice($seen, 3))->toBe([['grande', 400, 3, 2], ['grande', 460, 3, 2]]);
    Queue::assertPushed(AdvanceFlowRun::class, 465);

    // Ya entraron todos: la vuelta siguiente no repite a nadie.
    $this->travel(2)->minutes();
    app(CurrentWorkspace::class)->run($big, fn () => app()->call([new ReviewWatchesJob($big->id), 'handle']));
    expect(turnsIn($big))->toBe(460);
});

it('si otro proceso ya está revisando ese negocio, no se revisa dos veces a la vez', function () {
    $this->waitingWorld();
    Queue::fake([AdvanceFlowRun::class, ReviewWatchesJob::class]);
    turnsBusiness($this, $this->ws, 3);
    $busy = Cache::lock(RedisKey::for($this->ws->id, 'flow-watches'), 90);
    $busy->get();
    $review = fn () => $this->inside(fn () => app()->call([new ReviewWatchesJob($this->ws->id), 'handle']));

    $review();
    expect(turnsIn($this->ws))->toBe(0);
    $busy->release();
    $review();
    expect(turnsIn($this->ws))->toBe(3);
});
