<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Queries;

use App\Domain\Inbox\Queries\InboxMetrics;
use App\Domain\Services\Leads\Support\BroughtLeads;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Tu ritmo» (0.54.0, modulos.md M18 «Equipo de ventas»): cómo va una persona en el mes frente al mismo tramo del mes pasado
 * (del día 1 a la misma hora de hoy; si el mes pasado fue más corto, hasta su último día), en la zona del negocio:
 *
 * - **Ganados:** sus leads con `won_at` en el tramo, sin importar el embudo.
 * - **Dinero ganado:** lo de sus leads ganados (`LeadMoney`): el que ganó un pago cuenta lo que ha pagado, en su fecha.
 * - **Tasa de cierre:** ganados ÷ (ganados + perdidos) en el tramo; null si no cerró ninguno.
 * - **Atendidos:** sus leads con la primera respuesta en el tramo.
 * - **Tareas hechas:** las que marcó hechas en el tramo (`done_by`).
 * - **Ventas en el chat:** las de las métricas de la bandeja por quien mandó el enlace (`InboxMetrics::salesByPerson`).
 *   Aparte del dinero ganado: un pedido puede ser también el valor de un lead.
 * - **Ahora:** sus leads abiertos, los sin atender y sus tareas vencidas (no dependen del tramo).
 * - **Día a día:** el dinero ganado acumulado de cada día del mes y el del mismo día del mes pasado.
 *
 * Solo cifras de esa persona: nada de los clientes.
 */
final class SalesPace
{
    /** Tope de ventas para la línea del día a día (dos meses de una persona). */
    private const TREND_MAX = 5000;

    public function __construct(private readonly InboxMetrics $inbox) {}

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, string $userId, CarbonImmutable $now): array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $local = $now->setTimezone($tz);
        $from = $local->startOfMonth();
        $prevFrom = $from->subMonthNoOverflow();
        $elapsed = (int) $from->diffInSeconds($local, true);
        $prevTo = $prevFrom->addSeconds($elapsed);
        if ($prevTo->greaterThan($from)) {
            $prevTo = $from;
        }

        // Hasta este segundo incluido: lo que se ganó ahora mismo ya cuenta.
        $current = $this->period($workspace, $userId, $from, $local->addSecond());
        $previous = $this->period($workspace, $userId, $prevFrom, $prevTo);
        $open = DB::table('leads')->where('workspace_id', $workspace->id)->where('owner_id', $userId)->whereNull('won_at')->whereNull('lost_at')
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(first_response_at IS NULL), 0) AS unattended')->first();
        $overdue = DB::table('lead_tasks')->where('workspace_id', $workspace->id)->where('owner_id', $userId)->where('status', 'open')
            ->where('due_at', '<', $now->utc())->count();

        return [
            'from' => $from->toDateString(),
            'to' => $local->toDateString(),
            'previous_from' => $prevFrom->toDateString(),
            'previous_to' => $prevTo->toDateString(),
            'currency' => $workspace->currency,
            'current' => $current,
            'previous' => $previous,
            'now' => [
                'open' => (int) ($open->n ?? 0),
                'unattended' => (int) ($open->unattended ?? 0),
                'overdue_tasks' => $overdue,
            ],
            'days' => $this->days($workspace->id, $userId, $prevFrom, $from, $local, $tz),
        ];
    }

    /** @return array<string, mixed> */
    private function period(Workspace $workspace, string $userId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ws = $workspace->id;
        $between = fn (string $column) => fn ($q) => $q->where($column, '>=', $from->utc())->where($column, '<', $to->utc());
        $leads = fn () => DB::table('leads')->where('workspace_id', $ws)->where('owner_id', $userId);
        $wonCount = BroughtLeads::wonHere($leads()->whereNotNull('won_at')->where($between('won_at')))->count();
        $lostCount = BroughtLeads::lostHere($leads()->whereNotNull('lost_at')->where($between('lost_at')))->count();
        $sales = $this->inbox->salesByPerson($workspace, $from, $to)['by'][$userId] ?? ['orders' => 0, 'revenue' => '0.00'];

        return [
            'won' => $wonCount,
            'won_value' => Decimal::of((string) $this->money($ws, $userId, $from, $to)->sum('money.amount')),
            'lost' => $lostCount,
            'close_rate' => $wonCount + $lostCount > 0 ? round($wonCount / ($wonCount + $lostCount), 4) : null,
            'attended' => BroughtLeads::newHere($leads()->whereNotNull('first_response_at')->where($between('first_response_at')))->count(),
            'tasks_done' => DB::table('lead_tasks')->where('workspace_id', $ws)->where('status', 'done')->where('done_by', $userId)
                ->where($between('done_at'))->count(),
            'chat_sales' => ['orders' => (int) $sales['orders'], 'revenue' => (string) $sales['revenue']],
        ];
    }

    private function money(string $workspaceId, string $userId, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return LeadMoney::entries($workspaceId, $from, $to, fn (Builder $q): Builder => $q->where('leads.owner_id', $userId));
    }

    /**
     * El dinero ganado acumulado por día del mes: `value` el de este mes hasta hoy y `previous` el del mismo día del mes
     * pasado (si el mes pasado no tuvo ese día, el total del mes).
     *
     * @return list<array{day: int, value: string, previous: string}>
     */
    private function days(string $workspaceId, string $userId, CarbonImmutable $prevFrom, CarbonImmutable $from, CarbonImmutable $local, string $tz): array
    {
        $current = [];
        $previous = [];
        $rows = $this->money($workspaceId, $userId, $prevFrom, $local->addSecond())->orderBy('money.at')->limit(self::TREND_MAX)->get(['money.at', 'money.amount']);
        foreach ($rows as $r) {
            $at = CarbonImmutable::parse((string) $r->at, 'UTC')->setTimezone($tz);
            $day = (int) $at->day;
            if ($at->greaterThanOrEqualTo($from)) {
                $current[$day] = Decimal::add($current[$day] ?? '0.00', Decimal::of((string) $r->amount));
            } else {
                $previous[$day] = Decimal::add($previous[$day] ?? '0.00', Decimal::of((string) $r->amount));
            }
        }

        $out = [];
        $sum = '0.00';
        $prevSum = '0.00';
        $prevDays = $prevFrom->daysInMonth;
        for ($day = 1; $day <= (int) $local->day; $day++) {
            $sum = Decimal::add($sum, $current[$day] ?? '0.00');
            if ($day <= $prevDays) {
                $prevSum = Decimal::add($prevSum, $previous[$day] ?? '0.00');
            }
            $out[] = ['day' => $day, 'value' => $sum, 'previous' => $prevSum];
        }

        return $out;
    }
}
