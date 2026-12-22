<?php

declare(strict_types=1);

namespace App\Domain\Flows\Console;

use App\Domain\Flows\Actions\EnterFlow;
use App\Domain\Flows\Jobs\AdvanceFlowRun;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\SecondPurchaseDays;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cada hora: disparadores por fecha de un atributo y por umbral (modulos.md M09).
 *
 * - Fecha: cumpleaños, aniversario de la primera compra, fecha esperada de
 *   próxima compra ± N días y «segunda compra» (un pedido y ya pasó el tiempo
 *   mediano hasta la segunda en el espacio de trabajo). Entran a partir de la
 *   hora configurada (local) con `trigger_key` `date:{contacto}:{día}`: una vez por día.
 * - Umbral: el contacto cruza el valor (`threshold:{contacto}`, una sola vez).
 *
 * Los que ya entraron con su clave no vuelven a ser candidatos en las vueltas siguientes, y las fechas con hora se
 * buscan por rango (0.42.0, rendimiento).
 */
final class DateTriggersCommand extends Command
{
    protected $signature = 'igr:flows:date-triggers {--now= : Fecha y hora de referencia (pruebas)}';

    protected $description = 'Hace entrar a los contactos a flujos por fecha o umbral';

    /** Columnas que un umbral puede mirar. */
    public const METRICS = ['orders_count', 'revenue_total_ws', 'aov_ws', 'engagement_score', 'lead_score', 'predicted_clv_12m_ws', 'churn_risk'];

    /** Las que son un monto en la moneda del negocio (0.76.0, `Commerce\Support\CurrencyChange`). */
    public const MONEY_METRICS = ['revenue_total_ws', 'aov_ws', 'predicted_clv_12m_ws'];

    private const PER_FLOW = 5000;

    public function handle(EnterFlow $enter, CurrentWorkspace $current): int
    {
        $now = $this->option('now') ? CarbonImmutable::parse((string) $this->option('now')) : CarbonImmutable::now();
        $flows = Flow::withoutWorkspaceScope()->where('status', Flow::ACTIVE)->get()
            ->filter(fn (Flow $f) => in_array($f->trigger['type'] ?? null, ['date', 'threshold'], true));
        $entered = 0;
        foreach ($flows as $flow) {
            $workspace = Workspace::query()->find($flow->workspace_id);
            if ($workspace === null) {
                continue;
            }
            $entered += $current->run($workspace, function () use ($flow, $workspace, $now, $enter): int {
                $count = 0;
                foreach ($this->candidates($flow, $workspace, $now) as [$contactId, $key]) {
                    $run = $enter->handle($flow, $contactId, $key, ['trigger' => (string) ($flow->trigger['type'] ?? 'date'), 'props' => ['attribute' => $flow->trigger['attribute'] ?? $flow->trigger['metric'] ?? null]]);
                    if ($run !== null) {
                        AdvanceFlowRun::dispatch($run->workspace_id, $run->id);
                        $count++;
                    }
                }

                return $count;
            });
        }
        $this->line("Entradas: {$entered}");

        return self::SUCCESS;
    }

    /** @return list<array{0: string, 1: string}> contacto y trigger_key */
    private function candidates(Flow $flow, Workspace $workspace, CarbonImmutable $now): array
    {
        $trigger = (array) $flow->trigger;
        $local = $now->setTimezone($workspace->timezone ?: 'America/Bogota');
        $base = DB::table('contacts')->where('workspace_id', $workspace->id)->whereNull('merged_into_id');

        if (($trigger['type'] ?? null) === 'threshold') {
            $metric = (string) ($trigger['metric'] ?? '');
            $op = ['gte' => '>=', 'gt' => '>', 'lte' => '<=', 'lt' => '<'][$trigger['operator'] ?? 'gte'] ?? '>=';
            if (! in_array($metric, self::METRICS, true) || ! is_numeric($trigger['value'] ?? null)) {
                return [];
            }
            $ids = self::notEntered($base->where($metric, $op, (float) $trigger['value']), $flow, 'threshold:', '')
                ->limit(self::PER_FLOW)->pluck('id')->all();

            return array_values(array_map(fn ($id) => [(string) $id, 'threshold:'.$id], $ids));
        }

        if ($local->hour < (int) ($trigger['hour'] ?? 9)) {
            return [];
        }
        $today = $local->toDateString();
        $md = $local->format('m-d');
        $offset = (int) ($trigger['offset_days'] ?? 0);
        // Rangos en lugar de DATE(columna) = día: el mismo resultado y usan los índices (workspace_id, columna) (0.42.0).
        // Las columnas de fecha (sin hora) se comparan tal cual.
        $onDay = fn (Builder $q, string $column, CarbonImmutable $day) => $q->where($column, '>=', $day->toDateString().' 00:00:00')
            ->where($column, '<', $day->addDay()->toDateString().' 00:00:00');
        $query = match ($trigger['attribute'] ?? null) {
            // Cumpleaños y aniversario van por mes y día (cualquier año): DATE_FORMAT sobre las filas del espacio de trabajo.
            'birthday' => $base->whereNotNull('birthday')->where(function ($q) use ($md, $local) {
                $q->whereRaw("DATE_FORMAT(birthday, '%m-%d') = ?", [$md]);
                // 29 de febrero: se celebra el 28 en los años no bisiestos.
                if ($md === '02-28' && ! $local->isLeapYear()) {
                    $q->orWhereRaw("DATE_FORMAT(birthday, '%m-%d') = '02-29'");
                }
            }),
            'first_order_anniversary' => $base->whereNotNull('first_order_at')->where('first_order_at', '<', $local->subDays(300)->utc())
                ->whereRaw("DATE_FORMAT(first_order_at, '%m-%d') = ?", [$md]),
            'expected_next_order_at' => $onDay($base, 'expected_next_order_at', $local->subDays($offset)),
            // M13: próximo vencimiento de puntos (solo si de verdad vencen puntos ese día).
            'points_expiring_at' => $base->where('points_expiring', '>', 0)->where('points_expiring_at', $local->subDays($offset)->toDateString()),
            // Flujo 20: fecha de renovación (importación, API o perfil).
            'renewal_at' => $base->whereNull('deleted_at')->where('renewal_at', $local->subDays($offset)->toDateString()),
            'second_purchase_due' => $onDay($base->where('orders_count', 1), 'first_order_at',
                $local->subDays(SecondPurchaseDays::for($workspace->id)['days'] - $offset)),
            default => null,
        };
        if ($query === null) {
            return [];
        }

        return array_values(array_map(fn ($id) => [(string) $id, 'date:'.$id.':'.$today],
            self::notEntered($query, $flow, 'date:', ':'.$today)->limit(self::PER_FLOW)->pluck('id')->all()));
    }

    /**
     * Sin los que ya entraron con esta misma clave (`trigger_key` es única por flujo): antes cada vuelta de cada hora
     * los volvía a pasar por EnterFlow, que los rechazaba en la base; y con más de PER_FLOW ya entrados (umbral), los
     * nuevos nunca llegaban a la lista. Usa el índice único (flow_id, trigger_key).
     */
    private static function notEntered(Builder $query, Flow $flow, string $prefix, string $suffix): Builder
    {
        return $query->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('flow_runs as fr')
            ->where('fr.workspace_id', $flow->workspace_id)->where('fr.flow_id', $flow->id)
            ->whereRaw('fr.trigger_key = CONCAT(?, contacts.id, ?)', [$prefix, $suffix]));
    }
}
