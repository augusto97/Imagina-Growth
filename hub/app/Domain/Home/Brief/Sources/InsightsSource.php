<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Sources;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Brief\FindsBriefPoint;
use App\Domain\Home\Brief\MorningBrief;
use App\Domain\Intelligence\Ai\Agent\Data\FrictionRow;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Intelligence\Insights\Queries\OpenInsights;
use App\Domain\Intelligence\Insights\Support\InsightActions;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Lang;

/**
 * Las recomendaciones abiertas (0.89.0, `OpenInsights`: las mismas de su pantalla). La que pide escribirle a un grupo deja lista la campaña;
 * la que pide prender algo, lo prende desde la hoja; las demás llevan al lugar.
 */
final class InsightsSource implements BriefSource, FindsBriefPoint
{
    /** Cuántas salen a la vez; las demás están en Recomendaciones. */
    public const LIMIT = 3;

    /** Las letras que caben en el botón de un punto, también en un celular. */
    private const BUTTON = 34;

    private const URGENCY = ['critical' => BriefPoint::LOSING, 'warning' => BriefPoint::GAIN, 'opportunity' => BriefPoint::GAIN];

    public function __construct(private readonly OpenInsights $insights, private readonly AgentSource $agent) {}

    public function group(): string
    {
        return 'insights';
    }

    public function points(Workspace $workspace, BriefContext $context): array
    {
        $currency = (string) ($workspace->currency ?: 'COP');
        $out = [];
        // Los temas que la IA pasa al equipo se dicen como lo que la frena, que se contesta ahí mismo (`AgentSource`): no salen dos veces.
        $told = AgentSource::sees($context) && array_filter($this->agent->frictions($workspace, $context), fn (FrictionRow $row): bool => $row->question !== null) !== [] ? ['ai_handoff_topics'] : [];
        foreach ($this->insights->get($workspace, $context->strategies)->whereNotIn('detector_key', $told) as $insight) {
            $point = $this->point($insight, $currency);
            // La que esa persona quitó, o la que su rol no puede atender, le deja el lugar a la que sigue.
            if (isset(MorningBrief::dismissed($workspace, $context)[$point->key]) || ($point->ability !== null && ! $context->role->can($point->ability))) {
                continue;
            }
            $out[] = $point;
            if (count($out) === self::LIMIT) {
                break;
            }
        }

        return $out;
    }

    public function find(Workspace $workspace, BriefContext $context, string $key): ?BriefPoint
    {
        $insight = str_starts_with($key, 'insight:') ? $this->insights->get($workspace, $context->strategies)->first(fn (Insight $i) => 'insight:'.$i->publicId() === $key) : null;

        return $insight === null ? null : $this->point($insight, (string) ($workspace->currency ?: 'COP'));
    }

    private function point(Insight $insight, string $currency): BriefPoint
    {
        $impact = (float) ($insight->estimated_impact_ws ?? 0);
        $facts = (array) ($insight->facts ?? []);
        [$fix, $action, $ability] = $this->fix($insight);
        $own = 'brief.insights.'.$insight->detector_key;
        $money = is_numeric($facts['historical_revenue'] ?? null) ? (float) $facts['historical_revenue'] : $impact;
        $params = ['count' => Money::number((int) ($facts['customers'] ?? 0)), 'amount' => Money::format($money, $currency)];

        return new BriefPoint(
            key: 'insight:'.$insight->publicId(), group: $this->group(), urgency: self::URGENCY[$insight->severity] ?? BriefPoint::IMPROVE,
            title: Lang::has($own.'.title') ? trans_choice($own.'.title', (int) ($facts['customers'] ?? 0), $params) : (string) $insight->title,
            why: match (true) {
                Lang::has($own.'.why') => __($own.'.why', $params),
                $impact > 0 => __('brief.insights.why', ['amount' => Money::estimate($impact, $currency)]),
                default => __('brief.insights.why_plain'),
            },
            action: $action, fix: $fix,
            magnitude: is_numeric($facts['magnitude'] ?? null) ? (float) $facts['magnitude'] : ($impact > 0 ? $impact : null),
            money: $impact > 0 ? $impact : null, ability: $ability,
        );
    }

    /** @return array{0: array{kind: string, to: string, payload: array<string, mixed>}, 1: string, 2: string|null} el arreglo, lo que dice el botón y el permiso para verlo */
    private function fix(Insight $insight): array
    {
        $action = (array) ($insight->recommended_action ?? []);
        $payload = (array) ($action['payload'] ?? []);
        $here = 'hallazgos/'.$insight->publicId();
        $text = fn (string $key): ?string => is_string($payload[$key] ?? null) && $payload[$key] !== '' ? $payload[$key] : null;
        $kind = $action['kind'] ?? 'link';
        if (in_array($kind, ['create_campaign', 'calendar_campaign'], true)) {
            // Quien no puede enviar campañas también lo ve: la deja lista para que alguien la apruebe.
            return [['kind' => 'campaign', 'to' => $here, 'payload' => ['insight' => $insight->publicId()]], __('brief.actions.campaign'), null];
        }
        $library = $kind === 'activate_flow' ? $text('library_key') : null;
        $strategy = $kind === 'activate_strategy' ? $text('strategy_key') : ($library !== null ? StrategyRegistry::forFlow($library) : null);
        if ($library !== null || $strategy !== null) {
            return [['kind' => 'flow', 'to' => $strategy !== null ? 'estrategias/'.$strategy : $here,
                'payload' => array_filter(['insight' => $insight->publicId(), 'library_key' => $library, 'strategy' => $strategy])], __('brief.actions.flow'), 'manageMarketing'];
        }
        // El botón dice lo que hace: si lleva a la pantalla donde se arregla, su propio texto; si se arregla fuera de la app o con un clic que está
        // en la recomendación (o el texto no cabe), «Ver la recomendación».
        $button = InsightActions::button($insight);
        $direct = $button !== null && $button['to'] !== $here && mb_strlen($button['label']) <= self::BUTTON;

        return [['kind' => 'link', 'to' => $direct ? $button['to'] : $here, 'payload' => ['insight' => $insight->publicId()]], $direct ? $button['label'] : __('brief.actions.insight'), null];
    }
}
