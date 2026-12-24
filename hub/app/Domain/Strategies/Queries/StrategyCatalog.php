<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Queries;

use App\Analytics\Semantic\HistoryStart;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Billing\Models\Plan;
use App\Domain\Onboarding\Support\Verticals;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Strategies\Blocks\BlockState;
use App\Domain\Strategies\Blocks\FlowBlock;
use App\Domain\Strategies\Blocks\GivesDiscount;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\Requirement;
use App\Domain\Strategies\Support\Requirements;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyDefinition;
use App\Domain\Strategies\Support\StrategyDiscount;
use App\Domain\Strategies\Support\StrategyPotential;
use App\Domain\Strategies\Support\StrategyResults;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\NavTools;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;

/**
 * El estado de cada estrategia en un espacio de trabajo y cómo se presenta (docs/diseno/rediseno-v2.md §6):
 *
 * - `not_in_plan`: el plan no incluye un módulo que necesita (se muestra el plan que lo incluye).
 * - `active`: su bloque principal está funcionando; `attention` si además tiene un problema (canal caído, plantilla
 *   rechazada, destino con errores, IA apagada…).
 * - `paused`: el bloque existe y se detuvo (o la persona la pausó).
 * - `needs_setup`: falta un requisito obligatorio (web, canal, plantilla aprobada…), con el enlace para resolverlo.
 * - `available`: lista para activarse con un clic.
 * - `coming_soon`: declarada, pero su flujo todavía no está en la biblioteca («Próximamente»); se vuelve disponible sola.
 *
 * El estado se lee en vivo de los bloques; el potencial y el resultado del mes vienen de su caché.
 */
final class StrategyCatalog
{
    public const STATUSES = ['available', 'needs_setup', 'active', 'waiting', 'paused', 'attention', 'not_in_plan', 'coming_soon'];

    /**
     * Los estados de una estrategia prendida: funcionando, con algo que revisar o esperando que Meta apruebe sus textos
     * de WhatsApp para empezar sola (0.28.0).
     */
    public const ON = ['active', 'attention', 'waiting'];

    /** Cuántas van en «Recomendadas para ti». */
    public const FOR_YOU = 6;

    public function __construct(private readonly StrategyPotential $potential, private readonly StrategyResults $results) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array{status: string, state: BlockState, requirements: list<Requirement>, missing_modules: list<string>}
     */
    public function evaluate(StrategyDefinition $definition, StrategyContext $ctx, array $options = []): array
    {
        return $ctx->remember('eval:'.$definition->key.':'.md5((string) json_encode($options)), function () use ($definition, $ctx, $options): array {
            $available = StrategyRegistry::available($definition);
            $missing = array_values(array_filter($definition->modules, fn (string $m) => ! $ctx->module($m)));
            $requirements = [];
            foreach ($definition->modules as $module) {
                $requirements[] = new Requirement('module', ! in_array($module, $missing, true), true, 'facturacion', ['module' => __('strategies.modules.'.$module)]);
            }
            foreach ($definition->requires as $key) {
                $requirements[] = Requirements::check($key, $ctx, $options);
            }
            if (! $available) {
                // Su flujo todavía no está en la biblioteca: «Próximamente», sin estado de bloque que leer.
                return ['status' => 'coming_soon', 'state' => BlockState::off(null), 'requirements' => $requirements, 'missing_modules' => $missing];
            }
            foreach ($definition->primary()->requirements($ctx, $options) as $requirement) {
                $requirements[] = $requirement;
            }
            $state = $definition->primary()->state($ctx);
            if ($state->status === BlockState::OFF && $ctx->row($definition->key)?->status === 'paused') {
                $state = BlockState::paused($state->to, $state->refs);
            }
            $blocking = array_filter($requirements, fn (Requirement $r) => $r->blocks());
            $status = match (true) {
                $missing !== [] => 'not_in_plan',
                $state->isOn() => $state->problems !== [] ? 'attention' : 'active',
                $state->status === BlockState::WAITING => $state->problems !== [] ? 'attention' : 'waiting',
                $state->status === BlockState::PAUSED => 'paused',
                $blocking !== [] => 'needs_setup',
                default => 'available',
            };

            return ['status' => $status, 'state' => $state, 'requirements' => $requirements, 'missing_modules' => $missing];
        });
    }

    /**
     * El catálogo completo para `GET strategies`. Con `vertical`, «Recomendadas para ti» se ordena para esa vertical
     * en lugar de la del negocio.
     *
     * @return array<string, mixed>
     */
    public function catalog(Workspace $workspace, ?string $vertical = null): array
    {
        $ctx = StrategyContext::for($workspace);
        $potentials = $this->potential->forWorkspace($workspace);
        $results = $this->results($ctx);
        // «Tus estrategias» arriba con su cambio frente al mismo tramo del mes anterior (0.34.0, revisión de módulos A7).
        $previous = $this->previousResults($ctx);
        $recommended = $this->recommended($ctx, 3, false, $vertical);
        $items = [];
        $before = '0.00';
        foreach (StrategyRegistry::all() as $definition) {
            $item = $this->present($definition, $ctx, $potentials, $results['strategies'], in_array($definition->key, $recommended, true), $vertical);
            if ($item['result'] !== null) {
                $prev = (string) ($previous['strategies'][$definition->key]['revenue'] ?? '0.00');
                $before = Decimal::add($before, $prev);
                $item += ['previous_revenue' => $prev, 'change_pct' => self::changePct((string) $item['result']['revenue'], $prev)];
            }
            $items[] = $item;
        }

        return [
            'business_type' => $ctx->businessType(),
            'vertical' => $vertical ?? $ctx->vertical(),
            'currency' => (string) ($workspace->currency ?: 'COP'),
            'month' => $results['month'],
            // El mismo tramo del mes anterior y lo que generaron ahí las estrategias que hoy tienen resultado.
            'previous' => ['from' => $previous['month']['from'], 'to' => $previous['month']['to'], 'revenue' => $before],
            // Lo que generó la plataforma sin ser de ninguna estrategia (0.84.0, M4): con lo de las estrategias suma el Inicio.
            'others' => array_values(array_map(fn (array $row) => ['bucket' => $row['bucket'], 'name' => (string) __('home.money.buckets.'.$row['bucket']), 'revenue' => $row['revenue'], 'orders' => $row['orders']],
                array_filter($results['breakdown'], fn (array $row) => $row['strategy'] === null))),
            'goals' => array_map(fn (string $g) => ['key' => $g, 'name' => __('strategies.goals.'.$g.'.name'), 'description' => __('strategies.goals.'.$g.'.description')], StrategyRegistry::GOALS),
            'recommended' => $recommended,
            'for_you' => $this->recommended($ctx, self::FOR_YOU, false, $vertical),
            'data' => $items,
        ];
    }

    /**
     * El detalle de `GET strategies/{key}`. Con `discount`, cómo queda si se prende con otro porcentaje o, con 0, sin el cupón
     * (0.84.0): cambian la vista previa y «Cómo funciona», y `discount` sigue diciendo el recomendado.
     *
     * @return array<string, mixed>|null
     */
    public function detail(Workspace $workspace, string $key, ?StrategyContext $ctx = null, ?int $percent = null): ?array
    {
        $definition = StrategyRegistry::find($key);
        if ($definition === null) {
            return null;
        }
        $ctx ??= StrategyContext::for($workspace);
        $results = $this->results($ctx);
        $item = $this->present($definition, $ctx, $this->potential->forWorkspace($workspace), $results['strategies'], in_array($key, $this->recommended($ctx, 3), true));
        $discount = StrategyDiscount::of($definition, $ctx);
        $primary = $definition->primary();
        $percent = ($discount['editable'] ?? false) ? $percent : null;
        $text = $this->texts($key, $ctx, $discount !== null && $percent !== 0);
        $parts = [];
        foreach ($definition->blocks as $i => $block) {
            if ($i > 0 && $block instanceof FlowBlock && ! $block->applies($ctx)) {
                continue;
            }
            $state = $block->state($ctx);
            $parts[] = [
                'kind' => $block->kind(),
                'key' => $block instanceof FlowBlock ? $block->libraryKey : null,
                // Lo que crea o prende, dicho para la persona («Automatización: Carrito abandonado»).
                'name' => $block instanceof FlowBlock ? __('strategies.parts.flow', ['name' => $block->libraryName()]) : __('strategies.parts.'.$block->kind()),
                'primary' => $i === 0,
                'status' => $state->status,
                'problems' => $state->problems,
                'ready' => ! $block instanceof FlowBlock || $block->ready($ctx),
                'to' => $state->to,
            ];
        }

        return array_replace($item, ['promise' => $text['promise']]) + [
            'steps' => $text['steps'],
            'preview' => $percent !== null && $primary instanceof GivesDiscount ? $primary->previewWith($ctx, $percent) : $primary->preview($ctx),
            'discount' => $discount,
            'parts' => $parts,
            'month' => $results['month'],
            'currency' => (string) ($workspace->currency ?: 'COP'),
        ];
    }

    /**
     * El orden de «Recomendadas para ti» para el negocio (todas las que su vertical recomienda, también las de
     * «Próximamente»): la lista de su vertical (`recommendedFor`) y, si es «tienda + servicios», intercalada con la de
     * la tienda. Con `vertical`, la de esa vertical.
     *
     * @return list<string>
     */
    public function rankedOrder(StrategyContext $ctx, ?string $vertical = null): array
    {
        return $ctx->remember('ranked:'.($vertical ?? '-'), function () use ($ctx, $vertical): array {
            $type = $ctx->businessType();
            if ($vertical !== null && $type !== 'both') {
                $type = Verticals::businessType($vertical);
            }
            $vertical ??= $ctx->vertical();
            $lists = [];
            if ($type === 'store' || $type === 'both') {
                $lists[] = Verticals::STORE;
            }
            if ($type === 'services' || $type === 'both') {
                $lists[] = $vertical === Verticals::STORE ? Verticals::OTHER : $vertical;
            }
            $ranked = [];
            $orders = $ctx->webCan(SiteCapabilities::ORDERS);
            foreach ($lists as $i => $list) {
                foreach (StrategyRegistry::rankedFor($list, $orders) as $place => $key) {
                    $rank = $orders ? StrategyRegistry::find($key)?->rankFor($list) ?? 99 : $place + 1;
                    $ranked[$key] = min($ranked[$key] ?? PHP_INT_MAX, $rank * 10 + $i);
                }
            }
            asort($ranked);

            return array_keys($ranked);
        });
    }

    /**
     * Las recomendadas que se pueden prender ya, en el orden de rankedOrder (contraentrega o pago pendiente según si
     * hay pedidos contraentrega), sin las de «Próximamente», las que el plan no incluye ni, salvo que `includeActive`
     * (el paso 5 del asistente las muestra con su interruptor), las que ya están prendidas (también la que espera a que
     * Meta apruebe sus textos: 0.84.0) o en pausa.
     *
     * @return list<string>
     */
    public function recommended(StrategyContext $ctx, int $limit, bool $includeActive = false, ?string $vertical = null): array
    {
        $hasCod = ($this->potential->forWorkspace($ctx->workspace)['cod_pending'] ?? null) !== null;
        $candidates = array_values(array_diff($this->rankedOrder($ctx, $vertical), [$hasCod ? 'payment_pending' : 'cod_confirm']));
        $out = [];
        foreach ($candidates as $key) {
            $definition = StrategyRegistry::find($key);
            if ($definition === null || ($vertical === null && ! $ctx->serves($definition))) {
                continue;
            }
            $status = $this->evaluate($definition, $ctx)['status'];
            if (in_array($status, ['not_in_plan', 'coming_soon'], true) || (! $includeActive && in_array($status, [...self::ON, 'paused'], true))) {
                continue;
            }
            $out[] = $key;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Las siguientes que conviene prender (para el Inicio): las recomendadas primero y después las que más potencial
     * en dinero tienen, sin las activas, las pausadas ni las que no están en el plan.
     *
     * @return list<string>
     */
    public function suggestions(StrategyContext $ctx, int $limit): array
    {
        $recommended = $this->recommended($ctx, 10);
        $potentials = $this->potential->forWorkspace($ctx->workspace);
        $rest = [];
        foreach (StrategyRegistry::all() as $definition) {
            if (in_array($definition->key, $recommended, true) || ! $ctx->serves($definition)) {
                continue;
            }
            if (in_array($this->evaluate($definition, $ctx)['status'], ['available', 'needs_setup'], true)) {
                $p = $definition->potential !== null ? ($potentials[$definition->potential] ?? null) : null;
                $rest[$definition->key] = [(float) ($p['estimated'] ?? 0), (float) ($p['value'] ?? 0), (int) ($p['count'] ?? 0)];
            }
        }
        uasort($rest, fn (array $a, array $b) => $b <=> $a);

        return array_slice([...$recommended, ...array_keys($rest)], 0, $limit);
    }

    /**
     * @return array{month: array{from: string, to: string}, strategies: array<string, array<string, mixed>>, breakdown: list<array<string, mixed>>}
     */
    public function results(StrategyContext $ctx): array
    {
        [$on, $afterHours] = $this->onStretches($ctx);

        return $this->results->forMonth($ctx->workspace, $on, $afterHours);
    }

    /**
     * Cuándo estuvo encendida cada estrategia que cuenta el dinero de un módulo (0.75.0), y si lo que vende la IA es de
     * «fuera de horario». Encendida sin saber desde cuándo (se prendió en la pantalla de su módulo): siempre. En pausa:
     * hasta que se pausó. Reanudada: también lo de antes de pausarla. Una que no está encendida ni tiene fechas no va.
     *
     * @return array{0: array<string, list<array{0: CarbonImmutable|null, 1: CarbonImmutable|null}>>, 1: bool}
     */
    private function onStretches(StrategyContext $ctx): array
    {
        return $ctx->remember('on_stretches', function () use ($ctx): array {
            $out = [];
            $afterHoursOn = false;
            foreach (StrategyResults::moduleOwners() as $key) {
                $on = $this->evaluate(StrategyRegistry::find($key) ?? throw new \LogicException($key), $ctx)['state']->isOn();
                $row = $ctx->row($key);
                $since = $row?->activated_at?->toImmutable();
                $until = $row?->paused_at?->toImmutable();
                if ($on) {
                    $out[$key] = $since !== null && $until !== null && $until->lt($since) ? [[null, $until], [$since, null]] : [[$row?->status === 'active' ? $since : null, null]];
                } elseif ($row?->status === 'paused' && $since !== null && $until !== null && $since->lt($until)) {
                    $out[$key] = [[$since, $until]];
                }
                $afterHoursOn = $afterHoursOn || ($on && $key === 'after_hours');
            }

            return [$out, $afterHoursOn || (isset($out['after_hours']) && ! isset($out['ai_sales_agent']))];
        });
    }

    /**
     * Los resultados del mismo tramo del mes anterior (0.15.0: «Tus estrategias» del Inicio con la flecha; desde la
     * 0.26.1 del 1 al mismo día y hora, `MoneyGenerated::sameStretchLastMonth`, no el mes completo).
     *
     * @return array{month: array{from: string, to: string}, strategies: array<string, array<string, mixed>>, breakdown: list<array<string, mixed>>}
     */
    public function previousResults(StrategyContext $ctx): array
    {
        [$from, $to] = MoneyGenerated::sameStretchLastMonth($ctx->workspace);
        // Un negocio que empezó a mitad del mes pasado no se compara: sin resultados de antes no hay flecha (0.84.0).
        if (! HistoryStart::covers(HistoryStart::of($ctx->workspace), $from, $to)) {
            return ['month' => ['from' => $from->toDateString(), 'to' => $to->subSecond()->toDateString()], 'strategies' => [], 'breakdown' => []];
        }
        [$on, $afterHours] = $this->onStretches($ctx);

        return $this->results->forPeriod($ctx->workspace, $from, $to, $on, $afterHours);
    }

    /**
     * Las ventas que forman el dinero del mes de una estrategia (0.34.0, A7: «Ver los pedidos»), con la misma regla de
     * dueño que su cifra (también quién es dueño de lo que vende la IA fuera de horario).
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function salesOf(StrategyContext $ctx, string $key, CarbonImmutable $from, CarbonImmutable $to, int $limit): array
    {
        [$on, $afterHours] = $this->onStretches($ctx);

        return $this->results->salesOf($ctx->workspace, $key, $from, $to, $on, $afterHours, $limit);
    }

    /** El cambio en porcentaje con un decimal, o null si antes fue 0 (sin flecha: no hay contra qué comparar). */
    public static function changePct(string $now, string $before): ?float
    {
        $b = (float) $before;

        return $b > 0 ? round(((float) $now - $b) / $b * 100, 1) : null;
    }

    /**
     * El resultado de cada estrategia en un periodo cualquiera (el Resumen de Resultados): `from` incluido y `to`
     * excluido, en la zona del espacio de trabajo.
     *
     * @return array{month: array{from: string, to: string}, strategies: array<string, array<string, mixed>>, breakdown: list<array<string, mixed>>}
     */
    public function resultsFor(StrategyContext $ctx, CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$on, $afterHours] = $this->onStretches($ctx);

        return $this->results->forPeriod($ctx->workspace, $from, $to, $on, $afterHours);
    }

    /**
     * @param  array<string, array<string, mixed>|null>  $potentials
     * @param  array<string, array<string, mixed>>  $results
     * @return array<string, mixed>
     */
    public function present(StrategyDefinition $definition, StrategyContext $ctx, array $potentials, array $results, bool $recommended = false, ?string $vertical = null): array
    {
        $eval = $this->evaluate($definition, $ctx);
        $rank = array_search($definition->key, $this->rankedOrder($ctx, $vertical), true);
        $available = $eval['status'] !== 'coming_soon';
        $row = $ctx->row($definition->key);
        $text = $this->texts($definition->key, $ctx);
        $on = in_array($eval['status'], ['active', 'attention', 'paused'], true);

        return [
            'key' => $definition->key,
            'goal' => $definition->goal,
            'audience' => $definition->audience,
            'business_types' => $definition->businessTypes(),
            'verticals' => $definition->verticals ?? 'all',
            'relevant' => $ctx->serves($definition),
            'recommended' => $recommended,
            'recommended_rank' => $rank === false ? null : $rank + 1,
            'available' => $available,
            'unavailable_reason' => $available ? null : __('strategies.coming_soon'),
            'name' => $text['name'],
            'promise' => $text['promise'],
            'status' => $eval['status'],
            'problems' => array_map(fn (string $p) => [
                'code' => $p, 'message' => __('strategies.problems.'.$p), 'action' => __('strategies.pending.fix.'.$p), 'to' => PendingSteps::fixFor($p, $eval['state']),
            ], $eval['state']->problems),
            'modules' => $definition->modules,
            // Las herramientas que usa (0.15.0: pestaña «Herramientas» del catálogo, docs/diseno/enfoque-v3.md §2.1).
            'tools' => NavTools::forStrategy($definition),
            'plans' => $eval['missing_modules'] !== [] ? $this->plansWith($ctx, $eval['missing_modules']) : [],
            'requirements' => array_map(fn (Requirement $r) => $r->toArray(), $eval['requirements']),
            'abilities' => ['manageMarketing', ...$definition->abilities],
            'potential' => $definition->potential !== null ? ($potentials[$definition->potential] ?? null) : null,
            'result' => $on || ($results[$definition->key]['orders'] ?? 0) > 0 ? ($results[$definition->key] ?? null) : null,
            'manage_to' => $eval['state']->to,
            'activated_at' => $row?->activated_at?->toIso8601String(),
            'paused_at' => $row?->status === 'paused' ? $row->paused_at?->toIso8601String() : null,
        ];
    }

    /**
     * Nombre y promesa en la versión del negocio: la de servicios si existe y el negocio solo vende servicios (o si promete un
     * cupón y no hay una tienda que lo cree); con `coupon` en false, la que no habla de un cupón (0.84.0), si la estrategia tiene una.
     *
     * @return array{name: string, promise: string, steps: list<string>}
     */
    public function texts(string $key, StrategyContext $ctx, bool $coupon = true): array
    {
        $base = (array) __('strategies.items.'.$key);
        $services = is_array($base['services'] ?? null) ? $base['services'] : null;
        $plain = is_array($base['no_coupon'] ?? null) ? $base['no_coupon'] : null;
        $version = match (true) {
            $services !== null && ($ctx->speaksServices() || ($plain !== null && ! $ctx->canGiveCoupons())) => $services,
            ! $coupon && $plain !== null => $plain,
            default => [],
        };
        $pick = fn (string $field) => $version[$field] ?? $base[$field] ?? null;

        return [
            'name' => (string) ($pick('name') ?? $key),
            'promise' => (string) ($pick('promise') ?? ''),
            'steps' => array_values(array_map('strval', (array) ($pick('steps') ?? []))),
        ];
    }

    /**
     * Los planes públicos que incluyen esos módulos (para «Disponible en el plan…»).
     *
     * @param  list<string>  $modules
     * @return list<array{id: string, name: string}>
     */
    private function plansWith(StrategyContext $ctx, array $modules): array
    {
        $plans = $ctx->remember('plans', fn () => Plan::query()->offered()->orderBy('price_usd')->get(['id', 'name', 'modules']));
        $out = [];
        foreach ($plans as $plan) {
            if (array_diff($modules, (array) $plan->modules) === []) {
                $out[] = ['id' => (string) $plan->id, 'name' => (string) $plan->name];
            }
        }

        return $out;
    }
}
