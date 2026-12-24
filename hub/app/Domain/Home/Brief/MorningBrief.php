<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief;

use App\Domain\Flows\Models\Flow;
use App\Domain\Home\Actions\DismissTodayItem;
use App\Domain\Home\Models\HomeBriefFix;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «Para hoy», la única lista (0.89.0, docs/diseno/se-mantiene-solo.md §2): el Inicio, el resumen de la mañana y «¿qué hago hoy?» en
 * «Pregúntale a la IA» la piden aquí, así dicen lo mismo, con las mismas cifras y en el mismo orden.
 *
 * - **Orden:** lo que pierde dinero ahora, lo que puede traer más y lo que mejora (`BriefPoint::URGENCIES`), y en cada uno primero lo que
 *   falta por conectar (sin eso no funciona lo demás). Lo que se está perdiendo va por grupo (`GROUPS`: muchos que escriben por lo mismo ahora
 *   (0.93.0), un pago por revisar, un caso vencido o una automatización detenida, antes que una recomendación); lo que puede traer más, por el
 *   dinero en juego.
 * - **Un punto por grupo** entre los tres primeros: nunca tres cosas de lo mismo. Lo demás queda en «Ver los otros».
 * - **Nada repetido:** una automatización o una estrategia sale una vez aunque la digan dos fuentes (gana la que va primero), y lo que se
 *   arregla con una sola cosa, también. Cada punto dice su causa en `fix.payload.cause` (una o varias) o al final de su clave: la de un aviso
 *   rojo de arriba, que ya lo cuenta (`HomeConversations::alerts`), o el canal que falta (`channel:email`, `channel:whatsapp`).
 * - Lo que la persona descartó no vuelve hasta su fecha (`DismissTodayItem`), ni lo que ya quedó hecho aunque su fuente no se entere
 *   (`HomeBriefFix::hides`).
 *
 * Corre con el espacio de trabajo activo. Se arma una vez por petición (va en la memoria del `StrategyContext`).
 */
final class MorningBrief
{
    public const TOP = 3;

    private const GROUPS = ['setup', 'incidents', 'money', 'cases', 'flows', 'strategy', 'agent', 'insights'];

    public function __construct(private readonly BriefSources $sources, private readonly HomeConversations $conversations) {}

    public function for(Workspace $workspace, BriefContext $context): Brief
    {
        return $context->strategies->remember('home.brief:'.$context->role->value.':'.($context->userId ?? ''), fn (): Brief => $this->build($workspace, $context));
    }

    private function build(Workspace $workspace, BriefContext $context): Brief
    {
        $points = $this->sources->points($workspace, $context);
        $dismissed = $points === [] ? [] : self::dismissed($workspace, $context);
        $fixes = $points === [] ? collect() : HomeBriefFix::query()->whereIn('status', [HomeBriefFix::DONE, HomeBriefFix::REQUESTED])
            ->whereIn('point_key', array_map(fn (BriefPoint $p) => $p->key, $points))->get()->keyBy('point_key');
        $points = array_values(array_filter($points, fn (BriefPoint $p) => (! $p->dismissible || ! isset($dismissed[$p->key])) && $fixes->get($p->key)?->hides($p) !== true));
        usort($points, self::compare(...));
        $points = $this->unrepeated($workspace, $context, $points);

        $top = [];
        $more = [];
        $groups = [];
        foreach ($points as $point) {
            if ($point->noticeOnly) {
                continue;
            }
            if (count($top) < self::TOP && ! isset($groups[$point->group])) {
                $groups[$point->group] = true;
                $top[] = $point;
            } else {
                $more[] = $point;
            }
        }

        $requested = $fixes->where('status', HomeBriefFix::REQUESTED)->map(fn (HomeBriefFix $fix) => (string) ($fix->kept('requested')['by'] ?? ''))->filter()->all();

        return new Brief($top, $more, array_values(array_filter($points, fn (BriefPoint $p) => $p->noticeOnly)), $requested);
    }

    /** El orden de la lista; con todo igual, la clave, para que no baile de una carga a otra. */
    public static function compare(BriefPoint $a, BriefPoint $b): int
    {
        $rank = function (BriefPoint $p): array {
            $group = self::position(self::GROUPS, $p->group);

            return [self::position(BriefPoint::URGENCIES, $p->urgency), $p->group === 'setup' ? 0 : 1, $p->urgency === BriefPoint::LOSING ? $group : 0, -($p->money ?? 0.0), $group, -($p->magnitude ?? 0.0), $p->key];
        };

        return $rank($a) <=> $rank($b);
    }

    /** @param list<string> $list */
    private static function position(array $list, string $value): int
    {
        $at = array_search($value, $list, true);

        return $at === false ? count($list) : (int) $at;
    }

    /**
     * Sin lo que ya grita arriba, con cada causa una sola vez (un correo desconectado frena la automatización y sus estrategias, y se arregla
     * conectándolo) y con cada automatización o estrategia una sola vez.
     *
     * @param  list<BriefPoint>  $points  en su orden
     * @return list<BriefPoint>
     */
    private function unrepeated(Workspace $workspace, BriefContext $context, array $points): array
    {
        $causes = array_map(self::causes(...), $points);
        $told = array_filter($causes) === [] ? [] : array_column(self::alerts($workspace, $context, $this->conversations), 'key');
        // Lo que dice la lista del Inicio, el aviso no lo cuenta además con otro punto.
        $listed = array_merge([], ...array_map(fn (BriefPoint $p, array $own) => $p->noticeOnly ? [] : $own, $points, $causes));
        $seen = [];
        $out = [];
        foreach ($points as $i => $point) {
            [$flows, $strategies] = self::about($point);
            // Se compara la automatización o, si el punto no es de una, la estrategia (con varias, si ya salieron todas).
            $own = $flows !== [] ? $flows : $strategies;
            if (array_intersect($causes[$i], $point->noticeOnly ? [...$told, ...$listed] : $told) !== [] || ($own !== [] && array_diff($own, $seen) === [])) {
                continue;
            }
            array_push($told, ...$causes[$i]);
            array_push($seen, ...$flows, ...$strategies, ...$this->strategiesOf($context, $flows));
            $out[] = $point;
        }

        return $out;
    }

    /**
     * Por qué pasa lo que dice un punto, para no contar dos veces lo que se arregla con una sola cosa: la clave del aviso rojo que ya lo dice
     * arriba o la causa que comparte con otros (`channel:email`). Va en `payload.cause` (una o varias) o al final de la clave (`flow_stopped:channel:email`).
     *
     * @return list<string>
     */
    private static function causes(BriefPoint $point): array
    {
        $causes = array_filter((array) ($point->fix['payload']['cause'] ?? []), is_string(...));

        return array_values(preg_match('/:(channel:[a-z]+)$/', $point->key, $match) === 1 ? [...$causes, $match[1]] : $causes);
    }

    /**
     * Lo que esa persona quitó de su lista, una vez por petición. Una fuente que solo trae sus primeros puntos lo salta para no gastar un lugar en ello.
     *
     * @return array<string, true>
     */
    public static function dismissed(Workspace $workspace, BriefContext $context): array
    {
        return $context->strategies->remember('home.dismissed:'.($context->userId ?? ''), fn (): array => DismissTodayItem::active($workspace, $context->userId));
    }

    /**
     * Los avisos rojos de arriba del Inicio, una vez por petición.
     *
     * @return list<array{key: string, to: string, count?: int}>
     */
    public static function alerts(Workspace $workspace, BriefContext $context, HomeConversations $conversations): array
    {
        return $context->strategies->remember('home.alerts', fn (): array => $conversations->alerts($workspace, $context->strategies));
    }

    /**
     * De qué automatizaciones y estrategias habla un punto, por lo que necesita su arreglo o por el lugar al que lleva.
     *
     * @return array{0: list<string>, 1: list<string>} automatizaciones (`fl_…`) y estrategias
     */
    public static function about(BriefPoint $point): array
    {
        $payload = $point->fix['payload'] ?? [];
        $strings = fn (string ...$keys): array => array_values(array_filter(array_merge(...array_map(fn (string $k) => array_values((array) ($payload[$k] ?? [])), $keys)), is_string(...)));
        $strategies = $strings('strategy', 'strategies');
        foreach ($strings('library_key') as $library) {
            $strategies[] = StrategyRegistry::forFlow($library) ?? 'library:'.$library;
        }
        if (preg_match('#(?:^|/)estrategias/([a-z0-9_]+)#', $point->fix['to'], $match) === 1) {
            $strategies[] = $match[1];
        }
        preg_match_all('/fl_[0-9A-Za-z]{26}/', implode(' ', [$point->key, $point->fix['to'], ...$strings('flow', 'flows')]), $flows);

        return [array_values(array_unique($flows[0])), array_values(array_unique($strategies))];
    }

    /**
     * Las estrategias de esas automatizaciones, para que «Recupera carritos» no salga otra vez al lado de su automatización detenida.
     *
     * @param  list<string>  $flows
     * @return list<string>
     */
    private function strategiesOf(BriefContext $context, array $flows): array
    {
        $out = [];
        foreach ($flows === [] ? [] : $context->strategies->libraryFlows() as $flow) {
            $strategy = in_array(Flow::ID_PREFIX.'_'.$flow->id, $flows, true) ? StrategyRegistry::forFlow((string) $flow->template_key) : null;
            if ($strategy !== null) {
                $out[] = $strategy;
            }
        }

        return $out;
    }
}
