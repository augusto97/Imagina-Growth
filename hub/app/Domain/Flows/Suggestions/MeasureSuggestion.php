<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Queries\FlowAnalytics;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cómo le fue a una mejora aplicada (0.89.0, docs/diseno/se-mantiene-solo.md §4): quienes entraron en los 14 días de después contra quienes
 * entraron en los 14 de antes, cada tramo visto al terminar, sin el grupo de control ni las pruebas y con el mismo criterio de `FlowAnalytics`
 * (la meta, sobre quienes no salieron por un filtro). Con menos de 30 personas en algún lado espera hasta los 28 días y, si tampoco, lo dice.
 * Si la automatización cambió otra vez, ya no se puede saber qué hizo cada cambio y no se compara.
 *
 * El otro asunto se mide contra el de siempre, que salió en los mismos días; el aviso de respuestas, por cuántas se contestaron en un día.
 */
final class MeasureSuggestion
{
    public const DAYS = 14;

    public const MAX_DAYS = 28;

    public const MIN_PEOPLE = 30;

    /** Las respuestas son pocas: con estas ya se cuenta qué pasó, sin decir si es mejor o peor. */
    private const MIN_REPLIES = 5;

    public const BETTER = 'better';

    public const SAME = 'same';

    public const WORSE = 'worse';

    /** Se cuenta lo que pasó, sin comparar. */
    public const TOLD = 'told';

    public const FEW = 'few';

    public const CHANGED = 'changed';

    public function __construct(private readonly FlowAnalytics $analytics) {}

    /** ¿Quedó medida? */
    public function handle(FlowSuggestion $suggestion, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();
        $applied = $suggestion->applied_at?->toImmutable();
        $flow = $suggestion->flow();
        if ($suggestion->status !== FlowSuggestion::APPLIED || $suggestion->result_at !== null || $applied === null || $now->lt($applied->addDays(self::DAYS))) {
            return false;
        }
        if ($flow === null || $flow->current_version_id !== $suggestion->applied_version_id) {
            return $this->save($suggestion, ['verdict' => self::CHANGED], $now, close: true);
        }
        $result = $this->compare($suggestion, $flow, $applied, self::DAYS);
        if ($result['verdict'] === self::FEW) {
            if ($now->lt($applied->addDays(self::MAX_DAYS))) {
                return false;
            }
            $published = FlowVersion::query()->find($suggestion->base_version_id)?->published_at?->toImmutable() ?? $applied;
            $result = $this->compare($suggestion, $flow, $applied, max(self::DAYS, min(self::MAX_DAYS, (int) $published->diffInDays($applied))));
        }

        return $this->save($suggestion, $result, $now);
    }

    /** @return array<string, mixed> */
    private function compare(FlowSuggestion $suggestion, Flow $flow, CarbonImmutable $applied, int $days): array
    {
        $before = [$suggestion->base_version_id, $applied->subDays($days), $applied];
        $after = [(string) $suggestion->applied_version_id, $applied, $applied->addDays($days)];
        [$kind, $b, $a, $min] = match (true) {
            $suggestion->rule === 'no_opens' => ['opens', $this->opens($flow, (string) $suggestion->fact('a'), $after), $this->opens($flow, (string) $suggestion->fact('b'), $after), self::MIN_PEOPLE],
            $suggestion->rule === 'unseen_replies' => ['replies', $this->replies($flow, $before), $this->replies($flow, $after), self::MIN_REPLIES],
            $flow->goalEvent() === null => ['engaged', $this->engaged($flow, $before), $this->engaged($flow, $after), self::MIN_PEOPLE],
            default => ['goal', $this->goals($flow, $before), $this->goals($flow, $after), self::MIN_PEOPLE],
        };
        $out = ['kind' => $kind, 'days' => $days, 'before' => $b, 'after' => $a, 'event' => $flow->goalEvent()];
        if ($suggestion->rule === 'coupon_first') {
            $out['coupons'] = ['before' => $this->coupons($flow, $before), 'after' => $this->coupons($flow, $after)];
        }

        return $out + ['verdict' => $kind === 'replies' ? ($a['people'] >= $min ? self::TOLD : self::FEW) : (min($b['people'], $a['people']) < $min ? self::FEW : $this->verdict($b, $a))];
    }

    /**
     * Con el 95 % de confianza de `FlowAnalytics`: una diferencia más chica puede ser casualidad.
     *
     * @param  array{people: int, reached: int}  $before
     * @param  array{people: int, reached: int}  $after
     */
    private function verdict(array $before, array $after): string
    {
        $group = fn (array $g): array => ['entered' => $g['people'], 'filtered' => 0, 'converted' => $g['reached']];
        $uplift = $this->analytics->uplift($group($after), $group($before));

        return ! ($uplift['significant'] ?? false) ? self::SAME : ($uplift['difference'] > 0 ? self::BETTER : self::WORSE);
    }

    /**
     * @param  array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}  $span  la versión, desde y hasta
     * @return array{people: int, reached: int}
     */
    private function goals(Flow $flow, array $span): array
    {
        $row = $this->runs($flow, $span)->whereRaw("COALESCE(r.exit_reason, '') <> 'filter'")
            ->selectRaw("COUNT(*) AS people, SUM(r.exit_reason = 'goal_reached' AND r.ended_at < ?) AS reached", [$span[2]->utc()->toDateTimeString()])->first();

        return ['people' => (int) ($row->people ?? 0), 'reached' => (int) ($row->reached ?? 0)];
    }

    /**
     * Sin una meta, quienes hicieron clic o respondieron.
     *
     * @param  array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}  $span
     * @return array{people: int, reached: int}
     */
    private function engaged(Flow $flow, array $span): array
    {
        $end = $span[2]->utc()->toDateTimeString();
        $did = $this->sent($flow, $span)->where(fn (Builder $q) => $q->where('m.clicked_at', '<', $end)->orWhere('m.replied_at', '<', $end))->distinct()->count('r.id');

        return ['people' => $this->goals($flow, $span)['people'], 'reached' => $did];
    }

    /**
     * @param  array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}  $span
     * @return array{people: int, reached: int}
     */
    private function opens(Flow $flow, string $node, array $span): array
    {
        $row = $this->sent($flow, $span)->whereRaw(FlowFigures::NODE.' = ?', [$node])->where('m.created_at', '<', $span[2]->utc())
            ->selectRaw('COUNT(*) AS people, SUM(COALESCE(m.opened_at, m.clicked_at) < ?) AS reached', [$span[2]->utc()->toDateTimeString()])->first();

        return ['people' => (int) ($row->people ?? 0), 'reached' => (int) ($row->reached ?? 0)];
    }

    /**
     * Personas que respondieron, y las que recibieron respuesta en un día.
     *
     * @param  array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}  $span
     * @return array{people: int, reached: int}
     */
    private function replies(Flow $flow, array $span): array
    {
        $replied = fn (): Builder => $this->sent($flow, $span)->where('m.channel', 'whatsapp')->where('m.replied_at', '<', $span[2]->subHours(FlowFigures::ANSWER_HOURS)->utc())->whereNotExists(FlowFigures::left(...));
        $people = $replied()->distinct()->count('m.contact_id');

        return ['people' => $people, 'reached' => $people - $replied()->whereNotExists(FlowFigures::answered(...))->distinct()->count('m.contact_id')];
    }

    /** @param  array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}  $span */
    private function coupons(Flow $flow, array $span): int
    {
        return DB::table('coupons_issued')->where('workspace_id', $flow->workspace_id)->where('source_type', 'flow')->where('source_id', $flow->id)->where('status', '!=', 'failed')
            ->where('created_at', '>=', $span[1]->utc())->where('created_at', '<', $span[2]->utc())->count();
    }

    /** @param  array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}  $span */
    private function runs(Flow $flow, array $span): Builder
    {
        return FlowFigures::real(DB::table('flow_runs as r'))->where('r.workspace_id', $flow->workspace_id)->where('r.flow_id', $flow->id)->where('r.flow_version_id', $span[0])
            ->where('r.started_at', '>=', $span[1]->utc())->where('r.started_at', '<', $span[2]->utc());
    }

    /** @param  array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}  $span */
    private function sent(Flow $flow, array $span): Builder
    {
        return $this->runs($flow, $span)->join('messages as m', fn ($join) => $join->on(DB::raw(FlowFigures::RUN), '=', 'r.id')->on('m.workspace_id', '=', 'r.workspace_id'))
            ->where('m.flow_id', $flow->id)->where('m.direction', 'out')->where('m.created_at', '>=', $span[1]->utc())
            ->where(fn (Builder $q) => $q->whereNotNull('m.sent_at')->orWhereIn('m.status', ['sent', 'delivered', 'read']));
    }

    /** @param  array<string, mixed>  $result */
    private function save(FlowSuggestion $suggestion, array $result, CarbonImmutable $now, bool $close = false): bool
    {
        return $suggestion->fill(['result' => $result, 'result_at' => $now, 'closed_at' => $close ? $now : null])->save();
    }
}
