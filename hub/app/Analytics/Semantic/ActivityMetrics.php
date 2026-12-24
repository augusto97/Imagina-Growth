<?php

declare(strict_types=1);

namespace App\Analytics\Semantic;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Reports\Queries\ChatResults;
use App\Domain\Services\Leads\Support\BroughtLeads;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Las métricas de chats, leads y citas de la capa semántica (0.29.0, revisión de módulos R8): las de «Pregúntale a tus
 * datos», la API y el MCP. Solo se parten por fecha y no llevan los filtros de los tableros (`MetricQuery` lo revisa).
 *
 * Las cifras son **las** de siempre, no otra definición: lo vendido desde los chats sale de
 * `MoneyGenerated::payments(..., 'conversations')` (la misma regla de `fromConversations`, el Inicio y los informes),
 * los chats de `ChatResults::customerMessages` (los de los informes), los leads ganados por su `won_at` y su valor con
 * `LeadMoney`, la misma regla de `MoneyGenerated`.
 */
final class ActivityMetrics
{
    private const CHAT_SALES = ['chat_sales', 'chat_orders', 'ai_chat_sales', 'team_chat_sales'];

    /**
     * @param  list<string>  $metrics  solo métricas de `Catalog::BY_DATE_ONLY`
     * @return list<array<string, mixed>> una fila sin dimensiones, o una por periodo con `date` (Y-m-d del inicio)
     */
    public function rows(Workspace $workspace, MetricQuery $q, Period $period, array $metrics): array
    {
        $byDate = $q->dimensions === ['date'];
        /** @var array<string, array<string, int|string>> $buckets */
        $buckets = [];
        $put = function (string $bucket, string $metric, int|string $value) use (&$buckets): void {
            $buckets[$bucket][$metric] = $value;
        };

        if (in_array('chats', $metrics, true)) {
            $query = ChatResults::customerMessages($workspace, $period->from, $period->to);
            foreach ($this->grouped($query, 'created_at', $period, $byDate, 'COUNT(DISTINCT conversation_id)') as $bucket => $n) {
                $put($bucket, 'chats', (int) $n);
            }
        }
        if (array_intersect(self::CHAT_SALES, $metrics) !== []) {
            foreach ($this->chatSales($workspace, $period, $byDate) as $bucket => $sums) {
                foreach ($sums as $metric => $value) {
                    $put($bucket, $metric, $value);
                }
            }
        }

        $leads = fn () => DB::table('leads')->where('workspace_id', $workspace->id);
        if (in_array('leads_new', $metrics, true)) {
            foreach ($this->grouped($this->between(BroughtLeads::newHere($leads()), 'created_at', $period), 'created_at', $period, $byDate, 'COUNT(*)') as $bucket => $n) {
                $put($bucket, 'leads_new', (int) $n);
            }
        }
        if (in_array('leads_won', $metrics, true)) {
            foreach ($this->grouped($this->between(BroughtLeads::wonHere($leads()->whereNotNull('won_at')), 'won_at', $period), 'won_at', $period, $byDate, 'COUNT(*)') as $bucket => $n) {
                $put($bucket, 'leads_won', (int) $n);
            }
        }
        if (in_array('leads_won_value', $metrics, true)) {
            foreach ($this->grouped(LeadMoney::entries($workspace->id, $period->from, $period->to), 'money.at', $period, $byDate, 'COALESCE(SUM(money.amount), 0)') as $bucket => $sum) {
                $put($bucket, 'leads_won_value', Decimal::of((string) $sum));
            }
        }

        $appointments = fn () => DB::table('appointments')->where('workspace_id', $workspace->id);
        if (in_array('appointments_booked', $metrics, true)) {
            foreach ($this->grouped($this->between($appointments(), 'created_at', $period), 'created_at', $period, $byDate, 'COUNT(*)') as $bucket => $n) {
                $put($bucket, 'appointments_booked', (int) $n);
            }
        }
        foreach (['appointments_completed' => 'completed', 'appointments_no_show' => 'no_show'] as $metric => $status) {
            if (in_array($metric, $metrics, true)) {
                $query = $this->between($appointments()->where('status', $status), 'starts_at', $period);
                foreach ($this->grouped($query, 'starts_at', $period, $byDate, 'COUNT(*)') as $bucket => $n) {
                    $put($bucket, $metric, (int) $n);
                }
            }
        }

        $rows = [];
        foreach ($byDate ? $buckets : ['' => $buckets[''] ?? []] as $bucket => $values) {
            $row = $byDate ? ['date' => (string) $bucket] : [];
            foreach ($metrics as $m) {
                $v = $values[$m] ?? 0;
                $row[$m] = Catalog::METRICS[$m]['unit'] === 'money' ? round((float) $v, 2) : (int) $v;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Lo vendido desde los chats por periodo: total, cuántas ventas, de la IA y del equipo.
     *
     * @return array<string, array<string, int|string>>
     */
    private function chatSales(Workspace $workspace, Period $period, bool $byDate): array
    {
        $out = [];
        foreach (app(MoneyGenerated::class)->payments($workspace, $period->from, $period->to, 'conversations') as $sale) {
            $bucket = $byDate && $sale['at'] !== null ? self::bucketOf(CarbonImmutable::parse((string) $sale['at'])->setTimezone($period->timezone), $period->granularity) : '';
            $sums = $out[$bucket] ?? ['chat_sales' => '0.00', 'chat_orders' => 0, 'ai_chat_sales' => '0.00', 'team_chat_sales' => '0.00'];
            $amount = (string) $sale['amount'];
            $sums['chat_sales'] = Decimal::add((string) $sums['chat_sales'], $amount);
            $sums['chat_orders'] = (int) $sums['chat_orders'] + $sale['count'];
            if ($sale['by'] === 'ai') {
                $sums['ai_chat_sales'] = Decimal::add((string) $sums['ai_chat_sales'], $amount);
            } elseif ($sale['by'] === 'team') {
                $sums['team_chat_sales'] = Decimal::add((string) $sums['team_chat_sales'], $amount);
            }
            $out[$bucket] = $sums;
        }

        return $out;
    }

    private function between(Builder $query, string $column, Period $period): Builder
    {
        return $query->where($column, '>=', $period->fromUtc())->where($column, '<', $period->toUtc());
    }

    /**
     * El agregado del periodo, o por día, semana (lunes) o mes en la zona del negocio. La columna y el agregado son
     * siempre textos fijos de esta clase, nunca entrada de la consulta.
     *
     * @param  literal-string  $column
     * @param  literal-string  $aggregate
     * @return array<string, int|string|float> periodo (Y-m-d, o '' sin fecha) → valor
     */
    private function grouped(Builder $query, string $column, Period $period, bool $byDate, string $aggregate): array
    {
        if (! $byDate) {
            return ['' => $query->selectRaw("{$aggregate} AS v")->value('v') ?? 0];
        }
        // El desfase de la zona va como parámetro, como en `MetricQueryRunner::orderRows`.
        $local = "DATE_ADD({$column}, INTERVAL ? SECOND)";
        $bucket = match ($period->granularity) {
            'week' => "DATE(DATE_SUB({$local}, INTERVAL WEEKDAY({$local}) DAY))",
            'month' => "DATE_FORMAT({$local}, '%Y-%m-01')",
            default => "DATE({$local})",
        };
        $rows = $query->selectRaw("{$bucket} AS d, {$aggregate} AS v", array_fill(0, substr_count($bucket, '?'), $period->offsetSeconds()))
            ->groupByRaw('d')->get();
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->d] = $row->v;
        }

        return $out;
    }

    private static function bucketOf(CarbonImmutable $local, string $granularity): string
    {
        return match ($granularity) {
            'week' => $local->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
            'month' => $local->startOfMonth()->toDateString(),
            default => $local->toDateString(),
        };
    }
}
