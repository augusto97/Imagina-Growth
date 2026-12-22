<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Queries;

use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\LeadFacts;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Indicadores de leads (M18) para la cohorte de leads creados en el periodo:
 * embudo por etapa (cuántos llegaron a cada una), tiempo hasta la primera
 * respuesta (mediana y dentro de 15 minutos) y el valor ganado en el periodo.
 * Por fuente van los leads que llegaron y los que se ganaron en el periodo
 * aunque hubieran llegado antes (0.76.0): suman lo mismo que «Valor ganado».
 * Todo sale de MariaDB. Con `$everyFunnel` (0.78.0, Resultados) los conteos son de
 * todos los embudos y solo el embudo por etapa es del que se pide.
 */
final class LeadKpis
{
    /** @return array<string, mixed> */
    public function handle(string $workspaceId, LeadPipeline $pipeline, CarbonImmutable $from, CarbonImmutable $to, ?string $ownerId = null, bool $everyFunnel = false): array
    {
        $inFunnel = fn ($q) => $pipeline->is_default ? $q->where('pipeline_id', $pipeline->id)->orWhereNull('pipeline_id') : $q->where('pipeline_id', $pipeline->id);
        $base = fn () => DB::table('leads')->where('workspace_id', $workspaceId)
            ->when(! $everyFunnel, fn ($q) => $q->where($inFunnel))
            ->when($ownerId !== null, fn ($q) => $q->where('owner_id', $ownerId));
        $cohort = fn () => $base()->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc());

        $total = (int) $cohort()->count();

        // Embudo: un lead «llegó» a una etapa abierta si está en ella, pasó por ella (historial) o
        // está más adelante (sin contar «perdido»); a ganado o perdido, si está o estuvo ahí.
        $order = [];
        $kinds = [];
        foreach ($pipeline->stages as $i => $s) {
            $order[$s['key']] = $i;
            $kinds[$s['key']] = $s['kind'];
        }
        $rows = $cohort()->where($inFunnel)->get(['id', 'stage']);
        $entered = $rows->count();
        $stageOf = $rows->mapWithKeys(fn ($r) => [(string) $r->id => (string) $r->stage])->all();
        $visited = array_map(fn (string $stage) => [$stage => true], $stageOf);
        DB::table('lead_activities')->where('workspace_id', $workspaceId)->where('kind', 'stage')
            ->whereIn('lead_id', array_keys($visited))->orderBy('id')->get(['lead_id', 'data'])
            ->each(function ($v) use (&$visited, $stageOf): void {
                $data = json_decode((string) $v->data, true);
                if (is_array($data) && isset($data['funnel'], $visited[(string) $v->lead_id])) {
                    $visited[(string) $v->lead_id] = [$stageOf[(string) $v->lead_id] => true]; // venía de otro embudo (0.78.0)
                }
                if (is_array($data) && is_string($data['to'] ?? null) && isset($visited[(string) $v->lead_id])) {
                    $visited[(string) $v->lead_id][$data['to']] = true;
                }
            });
        $furthest = array_map(function (array $stages) use ($order, $kinds): int {
            $max = 0;
            foreach (array_keys($stages) as $key) {
                if (($kinds[$key] ?? 'open') !== 'lost') {
                    $max = max($max, $order[$key] ?? 0);
                }
            }

            return $max;
        }, $visited);
        $funnel = [];
        foreach ($pipeline->stages as $i => $s) {
            $n = 0;
            foreach ($visited as $id => $stages) {
                $n += ($s['kind'] === 'open' ? $furthest[$id] >= $i : isset($stages[$s['key']])) ? 1 : 0;
            }
            $funnel[] = ['stage' => $s['key'], 'label' => $s['label'], 'kind' => $s['kind'], 'leads' => $n, 'rate' => $entered > 0 ? round($n / $entered, 4) : null];
        }

        $responses = $cohort()->whereNotNull('first_response_at')->selectRaw('TIMESTAMPDIFF(SECOND, created_at, first_response_at) AS s')->limit(20000)->pluck('s')
            ->map(fn ($v) => max(0, (int) $v))->sort()->values()->all();
        $answered = count($responses);
        $median = $answered > 0 ? ($answered % 2 === 1 ? $responses[intdiv($answered, 2)] : intdiv($responses[$answered / 2 - 1] + $responses[$answered / 2], 2)) : null;
        $within15 = count(array_filter($responses, fn (int $s) => $s <= 900));

        $won = $base()->whereNotNull('won_at')->where('won_at', '>=', $from->utc())->where('won_at', '<', $to->utc())
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(value_ws), 0) AS v')->first();
        $open = $base()->whereNull('won_at')->whereNull('lost_at')->selectRaw("COUNT(*) AS n, SUM(temperature = 'hot') AS hot, SUM(first_response_at IS NULL) AS unanswered")->first();
        $wonCohort = (int) $cohort()->whereNotNull('won_at')->count();
        $bySource = $this->bySource($base, $from, $to);

        return [
            'from' => $from->toDateString(),
            'to' => $to->subSecond()->toDateString(),
            'leads' => $total,
            'won_in_cohort' => $wonCohort,
            'conversion_rate' => $total > 0 ? round($wonCohort / $total, 4) : null,
            'won' => ['count' => (int) ($won->n ?? 0), 'value' => number_format((float) ($won->v ?? 0), 2, '.', '')],
            'open' => ['count' => (int) ($open->n ?? 0), 'hot' => (int) ($open->hot ?? 0), 'unanswered' => (int) ($open->unanswered ?? 0)],
            'first_response' => [
                'answered' => $answered,
                'unanswered' => $total - $answered,
                'median_seconds' => $median,
                'within_15m' => $within15,
                'within_15m_rate' => $total > 0 ? round($within15 / $total, 4) : null,
            ],
            'by_source' => $bySource,
            'funnel' => $funnel,
        ];
    }

    /**
     * Por fuente: los que llegaron y los que se ganaron en el periodo, sin importar cuándo llegaron. `conversion_rate`
     * es la de la cohorte (de los que llegaron, cuántos ya se ganaron) y `close_rate`, la de Resultados (de los que se
     * cerraron en el periodo, cuántos se ganaron).
     *
     * @param  Closure(): Builder  $base
     * @return list<array{channel: string, label: string, leads: int, won: int, won_value: string, conversion_rate: float|null, close_rate: float|null}>
     */
    private function bySource(Closure $base, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $range = [$from->utc()->toDateTimeString(), $to->utc()->toDateTimeString()];
        $arrived = 'created_at >= ? AND created_at < ?';
        $won = 'won_at >= ? AND won_at < ?';
        $rows = $base()->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('created_at', '>=', $range[0])->where('created_at', '<', $range[1]))
            ->orWhere(fn ($w) => $w->where('won_at', '>=', $range[0])->where('won_at', '<', $range[1]))
            ->orWhere(fn ($w) => $w->where('lost_at', '>=', $range[0])->where('lost_at', '<', $range[1])))
            ->selectRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(source, '$.channel')), 'unknown') AS channel,
                COALESCE(SUM({$arrived}), 0) AS leads, COALESCE(SUM({$arrived} AND won_at IS NOT NULL), 0) AS converted,
                COALESCE(SUM({$won}), 0) AS won, COALESCE(SUM(CASE WHEN {$won} THEN value_ws END), 0) AS won_value,
                COALESCE(SUM(lost_at >= ? AND lost_at < ?), 0) AS lost", array_merge(...array_fill(0, 5, $range)))
            ->groupBy('channel')->orderByDesc('leads')->orderByDesc('won')->get();
        $list = [];
        foreach ($rows as $r) {
            [$leads, $won, $lost] = [(int) $r->leads, (int) $r->won, (int) $r->lost];
            if ($leads + $won === 0) {
                continue; // solo se perdieron: no llegaron ni se ganaron en el periodo
            }
            $list[] = [
                'channel' => (string) $r->channel,
                'label' => LeadFacts::channelLabel((string) $r->channel === 'unknown' ? null : (string) $r->channel) ?? (string) __('Sin fuente'),
                'leads' => $leads,
                'won' => $won,
                'won_value' => number_format((float) $r->won_value, 2, '.', ''),
                'conversion_rate' => $leads > 0 ? round((int) $r->converted / $leads, 4) : null,
                'close_rate' => $won + $lost > 0 ? round($won / ($won + $lost), 4) : null,
            ];
        }

        return $list;
    }
}
