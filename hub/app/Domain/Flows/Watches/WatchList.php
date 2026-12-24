<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowWatch;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * A quién le toca entrar en una automatización «Cuando algo no pasa» (0.93.0, docs/diseno/reglas-y-ritmo.md §2.2).
 *
 * - **Solo lo que cumple su tiempo con la regla prendida.** Al encenderla, lo que ya había cumplido su tiempo no entra, salvo que la persona
 *   lo pida (`includeCurrent`): encender «30 minutos sin responder» no le escribe a los cuarenta que ya estaban así. Lo que todavía va
 *   contando sí entra cuando le toque: con «30 días sin comprar» no hay que esperar un mes para que empiece a servir.
 * - **Una vez por cada vez que pasa** (`flow_watch_hits`): si el cliente vuelve a escribir y otra vez nadie contesta, es otra espera.
 * - **Si se cayó algo**, lo que cumplió su tiempo hace más de `LOOK_BACK_DAYS` ya no viene al caso.
 */
final class WatchList
{
    /** Hasta dónde mira hacia atrás. `flow_watch_hits` se guarda más tiempo que esto, o lo viejo volvería a entrar. */
    public const LOOK_BACK_DAYS = 30;

    public function __construct(private readonly WatchedMoments $moments) {}

    /**
     * Lo que ya cumplió su tiempo y no ha entrado con esa espera: `thing_id`, `contact_id`, `since`, `site_id`, `tried` y `tries`.
     *
     * @param  CarbonInterface|null  $countsFrom  null: también lo que ya estaba así
     */
    public function due(Workspace $workspace, string $flowId, WatchRule $rule, ?CarbonInterface $countsFrom, CarbonImmutable $now): ?Builder
    {
        $moment = $this->moments->get($rule->moment);
        if ($moment === null) {
            return null;
        }
        $now = $now->utc();
        $from = $countsFrom !== null ? CarbonImmutable::instance($countsFrom)->utc() : null;
        $query = DB::query()->fromSub($moment->waiting($workspace, $rule->settings), 'w')
            ->leftJoin('flow_watch_hits as h', fn (JoinClause $join) => $join->on('h.thing_id', '=', 'w.thing_id')->where('h.flow_id', '=', $flowId));

        if ($moment->direction() === WatchedMoment::BEFORE) {
            $until = fn (CarbonImmutable $at): CarbonImmutable => $moment instanceof WatchedHorizon ? $moment->horizon($workspace, $rule->seconds, $at)->utc() : $at->addSeconds($rule->seconds);
            $query->where('w.since', '>', $now)->where('w.since', '<=', $until($now))
                // Se puso cuando ya faltaba menos: a esta regla nunca le llegó su hora.
                ->where(fn (Builder $q) => $q->whereNull('w.born')->orWhereRaw('w.born <= DATE_SUB(w.since, INTERVAL ? SECOND)', [$rule->seconds]))
                ->where(fn (Builder $q) => $q->whereNull('h.entered_at')->orWhereColumn('h.since', '<>', 'w.since'));
            if ($from !== null) {
                $query->where('w.since', '>', $until($from));
            }
        } else {
            $oldest = $now->subDays(self::LOOK_BACK_DAYS);
            $query->where('w.since', '<=', $rule->startedBy($workspace, $now))
                ->where('w.since', '>', $rule->startedBy($workspace, $from !== null && $from->greaterThan($oldest) ? $from : $oldest))
                ->where(fn (Builder $q) => $q->whereNull('h.entered_at')->orWhereColumn('h.entered_at', '<', 'w.since'));
        }

        return $query->select(['w.thing_id', 'w.contact_id', 'w.since', 'w.site_id', 'h.since AS tried', 'h.tries'])->orderBy('w.since')->orderBy('w.thing_id');
    }

    /**
     * Cuántas cosas ya están así en este momento: lo que se dice antes de encenderla («43 chats ya están así») y lo que entraría si la
     * persona las incluye. La misma consulta de la revisión: la cifra y lo que entra no pueden ser distintos.
     *
     * @param  array<string, mixed>  $trigger  el que se va a encender o a publicar
     */
    public function already(Workspace $workspace, string $flowId, array $trigger, ?CarbonImmutable $now = null): int
    {
        $rule = WatchRule::of($trigger);

        return $rule === null ? 0 : ($this->due($workspace, $flowId, $rule, null, $now ?? CarbonImmutable::now())?->reorder()->count() ?? 0);
    }

    /**
     * Deja la fila de esta automatización como debe estar: con una espera distinta vuelve a contar desde ahora; pausada, archivada o con
     * otro comienzo, no hay fila. Corre sola cada vez que se guarda una automatización (`Flows\ModuleServiceProvider`).
     */
    public static function sync(Flow $flow): void
    {
        $rule = $flow->isActive() ? WatchRule::of($flow->trigger) : null;
        $watch = FlowWatch::withoutWorkspaceScope()->find($flow->id);
        if ($rule === null) {
            $watch?->delete();

            return;
        }
        if ($watch?->signature === $rule->signature()) {
            return;
        }
        ($watch ?? new FlowWatch)->forceFill(['flow_id' => $flow->id, 'workspace_id' => $flow->workspace_id, 'moment' => $rule->moment,
            'signature' => $rule->signature(), 'counts_from' => now(), 'next_at' => now()])->save();
    }

    /** La persona pidió que también entre lo que ya estaba así cuando la encendió. */
    public static function includeCurrent(Flow $flow): void
    {
        FlowWatch::withoutWorkspaceScope()->whereKey($flow->id)->update(['counts_from' => null, 'next_at' => now()]);
    }

    /** Al borrar la automatización no queda nada de ella. */
    public static function forget(Flow $flow): void
    {
        FlowWatch::withoutWorkspaceScope()->whereKey($flow->id)->delete();
        DB::table('flow_watch_hits')->where('flow_id', $flow->id)->delete();
    }
}
