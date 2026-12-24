<?php

declare(strict_types=1);

namespace App\Domain\Agency\Support;

use App\Analytics\Semantic\HistoryStart;
use App\Domain\Agency\Jobs\RefreshClientFigures;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Commerce\Support\CurrencyChange;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Measurement\AdVisits\AdVisitsBrief;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Queries\SetupStatus;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lo que pesa de cada cliente en el tablero de la agencia (0.84.0, P17): el dinero del mes, lo vendido desde conversaciones, su
 * plan, si la IA puede responder y cómo va su configuración. Eran unas 40 consultas por cliente mientras la persona esperaba.
 *
 * El tablero muestra lo último calculado y, si pasó de `FRESH_SECONDS`, lo vuelve a calcular por la cola. De un cliente que
 * nunca se ha calculado se hacen hasta `NOW` en el momento y los demás llegan por la cola (la pantalla pregunta otra vez); si la
 * cola no corre, cada vuelta calcula otros cuantos. Mientras tanto ese cliente va como «calculando»: nunca con ceros. Un panel
 * abierto desde antes de la 0.84.0 no sabe leer eso: a ese se le calculan todos, como siempre (`$wait`).
 *
 * Desde la 0.94.0 trae también las citas del mes (`visits`, `AdVisitsBrief`): lo guardado antes no las tiene y se lee con `?? null`.
 *
 * @phpstan-type Visits array{currency: string, visits: int, arrived: int, upcoming: int, unmarked: int, spend: string|null, cost_per_arrival: string|null}
 * @phpstan-type Figures array{money: array<string, mixed>, sales: array{currency: string, total: string, orders: int}, inbox: bool, agent: bool, ai_reason: string|null,
 *     setup: array{finished: bool, completed: int, total: int}|null, plan: string|null, limits: array{orders: int|null, contacts: int|null}, visits?: Visits|null}
 */
final class ClientFigures
{
    /** Más viejo que esto se muestra igual y se vuelve a calcular. */
    public const FRESH_SECONDS = 120;

    /** Cuántos sin calcular se hacen mientras la persona espera, y hasta cuánto tiempo. */
    public const NOW = 3;

    private const NOW_SECONDS = 1.0;

    /** Lo último calculado se guarda un día: al abrir en la mañana se ve lo de ayer y enseguida lo de hoy. */
    private const KEEP_SECONDS = 86400;

    /** Un cálculo encolado no se vuelve a encolar en este rato; uno que falló no se reintenta. */
    private const BUSY_SECONDS = 120;

    /** Clientes por trabajo de la cola: con muchos, varios trabajos se reparten la lista. */
    private const PER_JOB = 20;

    public function __construct(
        private readonly MoneyGenerated $money,
        private readonly AiAvailability $availability,
        private readonly SetupStatus $setup,
        private readonly Entitlements $entitlements,
        private readonly CurrentWorkspace $current,
        private readonly AdVisitsBrief $visits,
    ) {}

    /**
     * @param  array<int, Workspace>  $workspaces
     * @param  bool  $wait  calcular todos los que falten antes de responder
     * @return array{rows: array<string, Figures|null>, failed: list<string>, refreshing: bool} null: todavía no se ha calculado; `failed`: los
     *                                                                                          que no se pudieron calcular hace un momento (se intenta otra vez en un rato)
     */
    public function forWorkspaces(array $workspaces, bool $wait = false): array
    {
        $keys = [];
        foreach ($workspaces as $ws) {
            $keys[$ws->id] = $this->key($ws);
        }
        $saved = $keys === [] ? [] : Cache::many(array_values($keys));
        $rows = [];
        $late = [];
        $left = self::NOW;
        $started = microtime(true);
        foreach ($workspaces as $ws) {
            $entry = $saved[$keys[$ws->id]] ?? null;
            if (is_array($entry) && isset($entry['at'], $entry['data'])) {
                $rows[$ws->id] = $entry['data'];
                if (now()->getTimestamp() - (int) $entry['at'] > self::FRESH_SECONDS) {
                    $late[] = $ws->id;
                }

                continue;
            }
            $rows[$ws->id] = null;
            if ($wait || ($left > 0 && microtime(true) - $started < self::NOW_SECONDS)) {
                $left--;
                $rows[$ws->id] = $this->refresh($ws);
            }
            if ($rows[$ws->id] === null) {
                $late[] = $ws->id;
            }
        }
        $failed = $this->failed($late);
        $late = array_values(array_diff($late, $failed));
        $this->queue($late);

        return ['rows' => $rows, 'failed' => $failed, 'refreshing' => $late !== []];
    }

    /**
     * Lo calcula y lo guarda. Si falla, queda anotado y ese cliente sigue con lo último que se supo: los demás no se enteran.
     *
     * @return Figures|null
     */
    public function refresh(Workspace $ws): ?array
    {
        $failed = self::failedKey($ws->id);
        if (Cache::has($failed)) {
            return null;
        }
        try {
            $data = $this->current->run($ws, fn (): array => $this->compute($ws));
        } catch (Throwable $e) {
            Cache::put($failed, 1, self::BUSY_SECONDS);
            Log::warning('igr.agency.figures_failed', ['workspace_id' => $ws->id, 'error' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);

            return null;
        }
        Cache::put($this->key($ws), ['at' => now()->getTimestamp(), 'data' => $data], self::KEEP_SECONDS);
        Cache::forget(self::busyKey($ws->id));

        return $data;
    }

    /** Por mes y por moneda: al empezar otro mes o al cambiar la moneda se calcula de nuevo. */
    public function key(Workspace $ws): string
    {
        return RedisKey::for($ws->id, 'agency:figures:'.CurrencyChange::stamp($ws).MoneyGenerated::month($ws)[0]->format('Y-m'));
    }

    /** @param  list<string>  $ids */
    private function queue(array $ids): void
    {
        $ids = array_values(array_filter($ids, fn (string $id): bool => Cache::add(self::busyKey($id), 1, self::BUSY_SECONDS)));
        foreach (array_chunk($ids, self::PER_JOB) as $chunk) {
            RefreshClientFigures::dispatch($chunk);
        }
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function failed(array $ids): array
    {
        $marks = $ids === [] ? [] : Cache::many(array_map(self::failedKey(...), $ids));

        return array_values(array_filter($ids, fn (string $id): bool => ($marks[self::failedKey($id)] ?? null) !== null));
    }

    private static function failedKey(string $workspaceId): string
    {
        return RedisKey::for($workspaceId, 'agency:figures:failed');
    }

    private static function busyKey(string $workspaceId): string
    {
        return RedisKey::for($workspaceId, 'agency:figures:busy');
    }

    /** @return Figures */
    private function compute(Workspace $ws): array
    {
        [$from, $to] = MoneyGenerated::month($ws);
        // Contra los mismos días del mes pasado, como el Inicio del cliente (0.76.0): con el mes pasado completo todos salían
        // en rojo a principio de mes.
        [$prevFrom, $prevTo] = MoneyGenerated::sameStretchLastMonth($ws);
        $stamp = 'agency:money:'.CurrencyChange::stamp($ws);
        $now = Cache::remember(RedisKey::for($ws->id, $stamp.$from->format('Y-m')), now()->addMinutes(10), fn () => $this->money->forWorkspace($ws, $from, $to));
        $prev = Cache::remember(RedisKey::for($ws->id, $stamp.MoneyGenerated::stretchKey($prevFrom, $prevTo)), now()->addHour(), fn () => $this->money->forWorkspace($ws, $prevFrom, $prevTo));
        $sales = HomeConversations::monthSales($ws, $this->money);
        $inbox = $this->entitlements->allows($ws, 'inbox');
        $setup = $this->setup->wizard($ws);

        return [
            'money' => ['currency' => $now['currency'], 'total' => $now['total'], 'orders' => $now['orders'], 'store_total' => $now['store_total'], 'share_pct' => $now['share_pct'],
                'previous_total' => $prev['total'],
                // Sin comparar con un mes en el que el negocio casi no existía (0.84.0): «+4.000 %» en un cliente nuevo no dice nada.
                'delta_pct' => (float) $prev['total'] > 0 && HistoryStart::covers(HistoryStart::of($ws), $prevFrom, $prevTo) ? round(((float) $now['total'] - (float) $prev['total']) / (float) $prev['total'] * 100, 1) : null,
                'top_module' => $now['modules'][0]['revenue'] > 0 ? $now['modules'][0]['key'] : null],
            'sales' => ['currency' => (string) $sales['currency'], 'total' => (string) $sales['total'], 'orders' => (int) $sales['orders']],
            'inbox' => $inbox,
            'agent' => $inbox && $this->entitlements->allows($ws, 'ai_agent'),
            'ai_reason' => $this->availability->reason($ws->id),
            'setup' => $setup !== null ? ['finished' => (bool) $setup['finished'], 'completed' => (int) $setup['completed'], 'total' => (int) $setup['total']] : null,
            'plan' => $this->entitlements->planFor($ws),
            'limits' => ['orders' => $this->entitlements->limit($ws, 'orders'), 'contacts' => $this->entitlements->limit($ws, 'contacts')],
            'visits' => $this->visits($ws, $from, $to),
        ];
    }

    /** @return Visits|null null: no tiene agenda o no se ha agendado nada este mes */
    private function visits(Workspace $ws, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        $v = $this->visits->of($ws, $from, $to);

        return $v === null ? null : ['currency' => $v['currency'], 'visits' => $v['visits'], 'arrived' => $v['arrived'], 'upcoming' => $v['upcoming'], 'unmarked' => $v['unmarked'],
            'spend' => $v['spend'], 'cost_per_arrival' => $v['cost_per_arrival']];
    }
}
