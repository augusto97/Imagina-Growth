<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Queries;

use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Insights\Support\InsightActions;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Dates\CalendarDays;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Las recomendaciones abiertas de un espacio de trabajo (0.84.0): **la única** forma de leerlas, para que
 * Recomendaciones, el Inicio, Resultados, los informes, la IA y el servidor MCP digan lo mismo. Antes de darlas las pone
 * al día (`settle`), sin esperar a la revisión de la noche:
 *
 * - despierta las pospuestas cuya fecha ya pasó;
 * - si lo que pedían prender ya está prendido (`StrategyCatalog::ON`), se haya prendido donde se haya prendido:
 *   - la cierra como atendida cuando el problema era ese (una automatización apagada) o cuando se empezó desde ella (un
 *     clic que quedó a medias, `recommended_action.started`), con `done.refs` y la fecha en que quedó prendido: así
 *     `ActionedSales` dice lo que vendió;
 *   - si la estrategia solo aliviaba el problema (se cayó la conversión, se agota un producto), sigue abierta con el enlace
 *     para revisarlo (`also`) en lugar del botón que ya no hace falta;
 * - si es una fecha del calendario comercial y ya llegó, la vence: no se ofrece preparar la campaña de un día que pasó.
 */
final class OpenInsights
{
    public const STATUSES = ['new', 'seen'];

    public function __construct(private readonly CurrentWorkspace $current, private readonly StrategyCatalog $catalog) {}

    /** @return Collection<int, Insight> de la más grave y con más dinero en juego a la menos */
    public function get(Workspace $workspace, ?StrategyContext $ctx = null): Collection
    {
        return $this->settle($workspace, $ctx)->whereIn('status', self::STATUSES)
            ->sortByDesc(fn (Insight $i) => [Insight::SEVERITY_ORDER[$i->severity] ?? 0, (float) $i->estimated_impact_ws, $i->id])->values();
    }

    /**
     * Pone al día las abiertas y las pospuestas, y las devuelve.
     *
     * @return Collection<int, Insight>
     */
    public function settle(Workspace $workspace, ?StrategyContext $ctx = null): Collection
    {
        return $this->current->run($workspace, function () use ($workspace, $ctx): Collection {
            Insight::wakeSnoozed();
            $ctx ??= StrategyContext::for($workspace);
            $today = CarbonImmutable::now(CalendarDays::zone($workspace->timezone))->toDateString();

            return Insight::query()->whereIn('status', [...self::STATUSES, 'snoozed'])->get()
                ->reject(fn (Insight $insight) => $this->passed($insight, $today) || $this->close($insight, $ctx))->values();
        });
    }

    /**
     * Volver a abrir una atendida: ya no cuenta como hecha y, si lo que pedía sigue prendido, lleva a verlo (con el botón
     * de prender se cerraría sola otra vez).
     */
    public function reopen(Workspace $workspace, Insight $insight): void
    {
        $this->current->run($workspace, function () use ($workspace, $insight): void {
            $action = (array) ($insight->recommended_action ?? []);
            unset($action['done'], $action['started']);
            $on = $this->turnedOn($action, StrategyContext::for($workspace));
            $insight->forceFill(['recommended_action' => $on !== null ? $on['see'] : ($action !== [] ? $action : null)])->save();
        });
    }

    /** Una fecha del calendario comercial que ya llegó: se vence sin esperar a la revisión de la noche. */
    private function passed(Insight $insight, string $today): bool
    {
        $date = $insight->getAttribute('period_end');
        if ($insight->detector_key !== 'commercial_moment' || ! $date instanceof CarbonInterface || $date->toDateString() > $today) {
            return false;
        }
        $insight->forceFill(['status' => 'expired'])->save();

        return true;
    }

    /** ¿Lo que pedía ya está prendido? La cierra como atendida o le deja solo el enlace para revisar. */
    private function close(Insight $insight, StrategyContext $ctx): bool
    {
        $action = (array) ($insight->recommended_action ?? []);
        $on = $this->turnedOn($action, $ctx);
        if ($on === null) {
            return false;
        }
        if ($action['kind'] !== 'activate_flow' && ! isset($action['started'])) {
            $insight->forceFill(['recommended_action' => $on['see']])->save();

            return false;
        }
        $at = $this->since($insight, $on);
        unset($action['started']);
        $action['done'] = ['result' => 'turned_on', 'at' => $at->toIso8601String(), 'refs' => $on['flows'] === [] ? [] : ['flows' => $on['flows']]];
        $insight->forceFill(['status' => 'actioned', 'dismissed_at' => $at, 'snoozed_until' => null, 'recommended_action' => $action])->save();

        return true;
    }

    /**
     * Lo que quedó prendido de lo que pide la acción, o null si todavía no (o si la acción no prende nada): las
     * automatizaciones que están andando (ninguna si es un botón o el chat de la web), desde cuándo lo sabe la estrategia y
     * el enlace para verlo.
     *
     * @param  array<string, mixed>  $action
     * @return array{flows: list<string>, activated_at: CarbonInterface|null, see: array{label: string, to: string}}|null
     */
    private function turnedOn(array $action, StrategyContext $ctx): ?array
    {
        $payload = (array) ($action['payload'] ?? []);
        $library = ($action['kind'] ?? null) === 'activate_flow' && is_string($payload['library_key'] ?? null) ? $payload['library_key'] : null;
        $key = match ($action['kind'] ?? null) {
            'activate_flow' => $library !== null ? StrategyRegistry::forFlow($library) : null,
            'activate_strategy' => is_string($payload['strategy_key'] ?? null) ? $payload['strategy_key'] : null,
            default => null,
        };
        $flows = $library !== null ? self::running($ctx->flows($library)->all()) : [];
        $also = is_array($action['also'] ?? null) ? InsightActions::link((string) ($action['also']['label'] ?? ''), (string) ($action['also']['to'] ?? '')) : null;
        $definition = $key !== null ? StrategyRegistry::find($key) : null;
        if ($definition !== null) {
            $eval = $this->catalog->evaluate($definition, $ctx);
            if (in_array($eval['status'], StrategyCatalog::ON, true)) {
                $row = $ctx->row($definition->key);
                $ids = [...($eval['state']->refs['flows'] ?? []), ...($row?->refList('flows') ?? [])];

                return [
                    'flows' => array_values(array_unique([...$flows, ...self::running($ctx->libraryFlows()->whereIn('id', $ids)->all())])),
                    'activated_at' => $row?->activated_at,
                    'see' => $also ?? InsightActions::link(__('Ver la estrategia'), 'estrategias/'.$definition->key),
                ];
            }
        }

        return $flows === [] ? null : ['flows' => $flows, 'activated_at' => null, 'see' => $also ?? InsightActions::link(__('Ver la automatización'), 'flujos/fl_'.$flows[0])];
    }

    /**
     * Desde cuándo está prendido: la fecha de la automatización o de la estrategia si es de después de la recomendación;
     * si se reanudó una que ya existía (su fecha es la de la primera vez), desde ahora.
     *
     * @param  array{flows: list<string>, activated_at: CarbonInterface|null, see: array{label: string, to: string}}  $on
     */
    private function since(Insight $insight, array $on): CarbonImmutable
    {
        $dates = $on['flows'] === []
            ? [$on['activated_at']]
            : Flow::query()->whereIn('id', $on['flows'])->get(['id', 'activated_at', 'waiting_since'])->map(fn (Flow $f) => $f->activated_at ?? $f->waiting_since)->all();
        $dates = array_filter($dates, fn (?CarbonInterface $date) => $date !== null && $insight->created_at !== null && $date->greaterThanOrEqualTo($insight->created_at));

        return $dates !== [] ? CarbonImmutable::instance(min($dates)) : CarbonImmutable::now();
    }

    /**
     * @param  array<int, \stdClass>  $flows  filas de `StrategyContext::libraryFlows`
     * @return list<string> los que están activos o esperando que Meta apruebe sus textos (se prenden solos)
     */
    private static function running(array $flows): array
    {
        return array_values(array_map(fn (\stdClass $f) => (string) $f->id,
            array_filter($flows, fn (\stdClass $f) => $f->status === Flow::ACTIVE || ($f->status === Flow::DRAFT && $f->waiting_since !== null))));
    }
}
