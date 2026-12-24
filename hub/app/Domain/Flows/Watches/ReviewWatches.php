<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

use App\Domain\Flows\Actions\EnterFlow;
use App\Domain\Flows\Actions\FinishRun;
use App\Domain\Flows\Engine\FlowEngine;
use App\Domain\Flows\Jobs\AdvanceFlowRun;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowWatch;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * La revisión de las automatizaciones «Cuando algo no pasa» de un negocio (0.93.0): mete lo que cumplió su tiempo y dice cuándo volver a
 * mirar. Una automatización o un chat con un error no detiene a los demás (`KeepGoing`): se vuelve a intentar en el siguiente minuto y, a
 * las `MAX_TRIES`, se deja.
 *
 * Va por turnos cortos (`SECONDS`): la cola de disparadores es de todos los clientes y en un servidor pequeño la atiende un solo proceso. Al que
 * se le juntan mil no le alcanza un turno y vuelve al final de la fila (`ReviewWatchesJob`), así que los demás no esperan a que termine.
 */
final class ReviewWatches
{
    /** Cómo se llama en el registro lo que no se pudo hacer (`igr.task.item_failed`). */
    public const TASK = 'flows.watches';

    /** Cuántas entran por automatización en cada turno, y de a cuántas. */
    private const PER_TURN = 200;

    private const BATCH = 50;

    /** Lo que dura un turno. Se mira entre un grupo y otro. */
    private const SECONDS = 5;

    private const MAX_TRIES = 5;

    /** Cada cuánto se mira una regla: la centésima parte de su tiempo, entre un minuto y un cuarto de hora. */
    private const EVERY = [60, 900];

    public function __construct(private readonly WatchedMoments $moments, private readonly WatchList $list, private readonly EnterFlow $enter, private readonly FinishRun $finish) {}

    /** Con el negocio como contexto. Devuelve si faltaron personas por entrar: quedan para el siguiente turno. */
    public function handle(Workspace $workspace): bool
    {
        $more = false;
        $deadline = microtime(true) + self::SECONDS;
        foreach (FlowWatch::query()->where('next_at', '<=', now())->orderBy('next_at')->orderBy('flow_id')->pluck('flow_id') as $flowId) {
            if (microtime(true) > $deadline) {
                return true; // las que faltan siguen vencidas: el próximo turno empieza por ellas
            }
            $ok = KeepGoing::run(self::TASK, function () use ($workspace, $flowId, $deadline, &$more): void {
                $more = $this->flow($workspace, (string) $flowId, $deadline) || $more;
            }, ['workspace' => $workspace->id, 'flow' => (string) $flowId]);
            if (! $ok) {
                FlowWatch::query()->whereKey($flowId)->update(['next_at' => now()->addMinutes(5)]);
            }
        }

        return $more;
    }

    private function flow(Workspace $workspace, string $flowId, float $deadline): bool
    {
        $flow = Flow::query()->find($flowId);
        if ($flow === null) {
            FlowWatch::query()->whereKey($flowId)->delete();

            return false;
        }
        WatchList::sync($flow); // por si algo la cambió sin pasar por el modelo
        $watch = FlowWatch::query()->find($flowId);
        $rule = WatchRule::of($flow->trigger);
        $moment = $rule !== null ? $this->moments->get($rule->moment) : null;
        if ($watch === null || $rule === null) {
            return false;
        }
        $now = CarbonImmutable::now()->utc();
        $rows = $moment === null ? [] : $this->list->due($workspace, $flow->id, $rule, $watch->counts_from, $now)?->limit(self::PER_TURN + 1)->get()->all() ?? [];
        $more = count($rows) > self::PER_TURN; // faltan por entrar
        $retry = false; // alguno falló: se vuelve a intentar en el siguiente minuto, no enseguida
        foreach (array_chunk(array_slice($rows, 0, self::PER_TURN), self::BATCH) as $batch) {
            if ($moment === null || microtime(true) > $deadline) {
                $more = true;

                break;
            }
            $props = $moment->props($workspace, array_values(array_map(fn (stdClass $row): string => (string) $row->thing_id, $batch)));
            $runs = $this->enter->together($workspace, function () use ($workspace, $flow, $rule, $moment, $batch, $props, &$retry): array {
                $runs = [];
                foreach ($batch as $row) {
                    $ok = KeepGoing::run(self::TASK, function () use ($workspace, $flow, $rule, $moment, $row, $props, &$runs): void {
                        $runs[] = $this->enter($workspace, $flow, $rule, $moment, $row, $props[(string) $row->thing_id] ?? null);
                    }, ['workspace' => $workspace->id, 'flow' => $flow->id, 'thing' => (string) $row->thing_id]);
                    $gaveUp = self::remember($flow, $row, $ok);
                    $retry = $retry || ! ($ok || $gaveUp);
                }

                return array_filter($runs);
            });
            foreach ($runs as $run) {
                AdvanceFlowRun::dispatch($run->workspace_id, $run->id);
            }
        }
        // Ya entró todo lo que estaba así cuando la encendieron: desde aquí, solo lo que cumpla su tiempo.
        $from = $watch->counts_from ?? ($more || $retry ? null : $now);
        FlowWatch::query()->whereKey($flowId)->update(['counts_from' => $from,
            'next_at' => $more || $retry ? $now : $now->startOfMinute()->addSeconds(max(self::EVERY[0], min(self::EVERY[1], intdiv($rule->seconds, 100))))]);

        return $more;
    }

    /** @param  array<string, mixed>|null  $props  null: ya no existe */
    private function enter(Workspace $workspace, Flow $flow, WatchRule $rule, WatchedMoment $moment, stdClass $row, ?array $props): ?FlowRun
    {
        if ($props === null) {
            return null;
        }
        $thing = (string) $row->thing_id;
        $since = CarbonImmutable::parse((string) $row->since, 'UTC');
        $this->retire($flow, (string) $row->contact_id, $thing);

        return $this->enter->handle($flow, (string) $row->contact_id, 'watch:'.$thing.':'.$since->getTimestamp(), [
            'trigger' => WatchRule::name($flow->trigger),
            'props' => $props,
            'watch' => WatchedRun::mark($workspace, $moment, $rule, $thing, $since),
        ] + (is_string($row->site_id) ? ['site_id' => $row->site_id] : []));
    }

    /**
     * El recorrido de la espera anterior de esta misma cosa sigue vivo —está en un «espera 2 horas»—, pero esa espera ya terminó: el
     * cliente volvió a escribir y otra vez nadie contesta. Termina para que entre la de ahora. Solo si la automatización la va a dejar
     * entrar: si no, se queda como está.
     */
    private function retire(Flow $flow, string $contactId, string $thing): void
    {
        $policy = (array) ($flow->reentry_policy ?? ['mode' => 'once']);
        $mode = $policy['mode'] ?? 'once';
        if ($mode === 'once') {
            return;
        }
        $again = $mode === 'every_days' ? now()->subDays(max(1, (int) ($policy['days'] ?? 30))) : null;
        foreach (FlowRun::query()->where('flow_id', $flow->id)->where('contact_id', $contactId)->whereIn('status', FlowRun::LIVE)->get() as $run) {
            if (WatchedRun::thing($run) !== $thing || ($again !== null && $run->started_at?->greaterThanOrEqualTo($again) === true)) {
                continue;
            }
            $lock = Cache::lock(FlowEngine::lockKey($run->id), 30);
            $lock->block(10);
            try {
                $run->refresh();
                $this->finish->handle($run, FlowRun::EXITED, WatchedRun::REASON);
            } finally {
                $lock->release();
            }
        }
    }

    /** Anota con qué espera quedó. Devuelve true si, de tanto fallar, ya no se vuelve a intentar. */
    private static function remember(Flow $flow, stdClass $row, bool $ok): bool
    {
        $tries = $ok ? 0 : ($row->tried === $row->since ? (int) $row->tries : 0) + 1;
        $gaveUp = $tries >= self::MAX_TRIES;
        DB::table('flow_watch_hits')->upsert([[
            'flow_id' => $flow->id, 'thing_id' => $row->thing_id, 'workspace_id' => $flow->workspace_id, 'since' => $row->since,
            'entered_at' => $ok || $gaveUp ? now() : null, 'tries' => $tries,
        ]], ['flow_id', 'thing_id'], ['since', 'entered_at', 'tries']);

        return $gaveUp;
    }
}
