<?php

use App\Domain\Agency\Jobs\RefreshClientFigures;
use App\Domain\Agency\Support\ClientFigures;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

/*
 * El tablero de la agencia responde igual de rápido con 2 clientes que con 50 (0.84.0, P17): lo que pesa de cada cliente (el
 * dinero del mes, el plan, la IA) sale de lo último calculado y se vuelve a calcular por la cola. Antes cada cliente eran unas 54
 * consultas mientras la persona esperaba.
 */

beforeEach(function () {
    FakeAiGateway::install();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 11:00', 'America/Bogota'));
    $this->w = AgencyWorld::make($this);
    Queue::fake([RefreshClientFigures::class]);
    $this->overview = fn (): array => $this->actingAs($this->w->owner)->getJson($this->w->api($this->w->a, 'agency/overview?partial=1'))->assertOk()->json();
    $this->row = fn (array $overview, Workspace $ws): array => collect($overview['clients'])->firstWhere('id', $ws->publicId());
    /** Clientes de más, hasta llegar a `$total`. */
    $this->grow = function (int $total): array {
        $added = [];
        for ($i = 3; $i <= $total; $i++) {
            $ws = $this->workspaceFor($this->userWith2fa(), 'Cliente '.$i);
            $old = $ws->account_id;
            $ws->forceFill(['account_id' => $this->w->agency->id])->save();
            DB::table('accounts')->where('id', $old)->delete();
            $added[] = $ws->refresh();
        }

        return $added;
    };
    $this->runJobs = function (): int {
        $jobs = Queue::pushed(RefreshClientFigures::class);
        $jobs->each(fn (RefreshClientFigures $job) => app()->call([$job, 'handle']));
        Queue::fake([RefreshClientFigures::class]);

        return $jobs->count();
    };
});

it('con todo calculado, 10 clientes cuestan las mismas consultas que 2', function () {
    $count = function (): int {
        ($this->overview)();
        ($this->runJobs)();
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->overview)();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };
    $two = $count();
    ($this->grow)(10);

    expect($count())->toBeLessThanOrEqual($two + 2)->and($two)->toBeLessThan(40);
});

it('la primera vez muestra a todos enseguida: calcula unos pocos y los demás llegan por la cola', function () {
    $more = ($this->grow)(8);
    AgencyWorld::order($more[5], 120000, ['attributed_flow_id' => strtoupper((string) Str::ulid())]);

    $first = ($this->overview)();
    $pending = collect($first['clients'])->where('pending', true);
    expect($first['clients'])->toHaveCount(8)
        ->and($pending)->toHaveCount(8 - ClientFigures::NOW)
        ->and($first['refreshing'])->toBeTrue()
        // De uno sin calcular no se inventa nada: ni un $0 ni «el agente está apagado».
        ->and($pending->first()['money'])->toBeNull()
        ->and($pending->first()['conversations']['sales'])->toBeNull()
        ->and($pending->first()['state']['signals'])->toBe([]);
    Queue::assertPushed(RefreshClientFigures::class, 1);

    // Preguntar otra vez no lo encola dos veces.
    ($this->overview)();
    Queue::assertPushed(RefreshClientFigures::class, 1);

    ($this->runJobs)();
    $done = ($this->overview)();
    expect(collect($done['clients'])->where('pending', true))->toHaveCount(0)
        ->and($done['refreshing'])->toBeFalse()
        ->and((float) ($this->row)($done, $more[5])['money']['total'])->toBe(120000.0)
        ->and((float) $done['totals']['money_by_currency']['COP'])->toBe(120000.0);
});

it('una cifra vieja se muestra mientras se calcula la nueva, sin hacer esperar', function () {
    ($this->overview)();
    AgencyWorld::order($this->w->a, 50000, ['attributed_flow_id' => strtoupper((string) Str::ulid())]);
    $this->travel(20)->minutes();

    $old = ($this->overview)();
    expect((float) ($this->row)($old, $this->w->a)['money']['total'])->toBe(0.0)->and($old['refreshing'])->toBeTrue()
        ->and(($this->row)($old, $this->w->a)['pending'])->toBeFalse();

    ($this->runJobs)();
    $new = ($this->overview)();
    expect((float) ($this->row)($new, $this->w->a)['money']['total'])->toBe(50000.0)->and($new['refreshing'])->toBeFalse();
});

it('si la cola no corre, cada vuelta calcula unos cuantos: la lista se termina de llenar', function () {
    ($this->grow)(7);
    ($this->overview)();
    ($this->overview)();
    $third = ($this->overview)();

    expect(collect($third['clients'])->where('pending', true))->toHaveCount(0);
});

it('un panel abierto desde antes de actualizar recibe a todos con sus cifras', function () {
    ($this->grow)(7);
    $old = $this->actingAs($this->w->owner)->getJson($this->w->api($this->w->a, 'agency/overview'))->assertOk()->json();

    expect($old['clients'])->toHaveCount(7)->and(collect($old['clients'])->whereNull('money'))->toHaveCount(0);
});

it('un cliente que falla no deja sin cifras a los demás', function () {
    $more = ($this->grow)(6);
    ($this->overview)();
    $ids = Queue::pushed(RefreshClientFigures::class)->first()->workspaceIds;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($ids): void {
        if (str_contains($sql, '`orders`') && in_array($ids[0], $bindings, true)) {
            throw new RuntimeException('se dañó');
        }
    });
    ($this->runJobs)();

    foreach (array_slice($ids, 1) as $id) {
        expect(Cache::has(app(ClientFigures::class)->key(Workspace::query()->findOrFail($id))))->toBeTrue();
    }
    expect(Cache::has(app(ClientFigures::class)->key(Workspace::query()->findOrFail($ids[0]))))->toBeFalse()->and($more)->toHaveCount(4);

    // La pantalla lo dice en ese cliente y deja de preguntar cada momento por él; en un rato se intenta otra vez.
    $after = ($this->overview)();
    $bad = collect($after['clients'])->firstWhere('failed', true);
    expect($after['refreshing'])->toBeFalse()->and($after['totals']['pending'])->toBe(1)
        ->and($bad['pending'])->toBeTrue()->and($bad['money'])->toBeNull();
    $this->travel(3)->minutes();
    expect(($this->overview)()['refreshing'])->toBeTrue();
});
