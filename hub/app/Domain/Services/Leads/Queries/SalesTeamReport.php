<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Queries;

use App\Domain\Inbox\Queries\ConnectedTime;
use App\Domain\Inbox\Queries\InboxMetrics;
use App\Domain\Services\Leads\Support\BroughtLeads;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Services\Leads\Support\LeadTeam;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * El informe por asesor (0.54.0, modulos.md M18 «Equipo de ventas»): por cada persona que atiende leads, en el periodo
 * (en la zona del negocio):
 *
 * - **Dinero ganado:** lo que sumaron sus leads ganados en el periodo (`LeadMoney`), sin importar el embudo: el valor del que ganó
 *   el equipo y, del que ganó un pago, lo que ha pagado, en su fecha.
 * - **Tasa de cierre:** ganados ÷ (ganados + perdidos) de los leads que cerró en el periodo; null si no cerró ninguno.
 * - **Leads nuevos:** los creados en el periodo que hoy están a su cargo.
 * - **Sin atender y tareas vencidas:** ahora mismo (no dependen del periodo): leads abiertos suyos sin primera respuesta
 *   y tareas abiertas suyas con la fecha pasada.
 * - **Primera respuesta:** la mediana del tiempo hasta la primera respuesta de sus leads nuevos.
 * - **Ventas en el chat y horas conectadas:** las mismas cifras de las métricas de la bandeja (`InboxMetrics::salesByPerson`,
 *   `ConnectedTime`). No se suman al dinero ganado: un pedido puede ser también el valor de un lead.
 *
 * Las personas son las del espacio de trabajo con un rol que usa leads, más quien tenga leads o tareas aunque ya no esté
 * (`member: false`). Lo que no tiene dueño va en `unassigned`. Solo cifras y nombres: nada de los clientes.
 */
final class SalesTeamReport
{
    /** Periodos: este mes, el mes pasado y los últimos 30 o 90 días. */
    public const PERIODS = ['month', 'last_month', '30', '90'];

    /** Tope de leads para la mediana de la primera respuesta. */
    private const RESPONSES_MAX = 20000;

    public function __construct(private readonly InboxMetrics $inbox) {}

    /**
     * Las fechas del periodo en la zona del negocio: `to` es exclusivo.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable}
     */
    public static function range(string $period, string $timezone, CarbonImmutable $now): array
    {
        $local = $now->setTimezone($timezone);
        $tomorrow = $local->addDay()->startOfDay();

        return match ($period) {
            'last_month' => ['from' => $local->startOfMonth()->subMonthNoOverflow(), 'to' => $local->startOfMonth()],
            '30', '90' => ['from' => $tomorrow->subDays((int) $period), 'to' => $tomorrow],
            default => ['from' => $local->startOfMonth(), 'to' => $tomorrow],
        };
    }

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): array
    {
        $ws = $workspace->id;
        $leads = fn () => DB::table('leads')->where('workspace_id', $ws);
        $between = fn (string $column) => fn ($q) => $q->where($column, '>=', $from->utc())->where($column, '<', $to->utc());

        $created = BroughtLeads::newHere($leads()->where($between('created_at')))->selectRaw('owner_id, COUNT(*) AS n')->groupBy('owner_id')->pluck('n', 'owner_id');
        $won = BroughtLeads::wonHere($leads()->whereNotNull('won_at')->where($between('won_at')))->selectRaw('owner_id, COUNT(*) AS n')->groupBy('owner_id')->pluck('n', 'owner_id');
        $money = LeadMoney::entries($ws, $from, $to)->selectRaw('leads.owner_id, SUM(money.amount) AS v')->groupBy('leads.owner_id')->pluck('v', 'owner_id');
        $lost = BroughtLeads::lostHere($leads()->whereNotNull('lost_at')->where($between('lost_at')))->selectRaw('owner_id, COUNT(*) AS n')->groupBy('owner_id')->pluck('n', 'owner_id');
        $open = $leads()->whereNull('won_at')->whereNull('lost_at')->selectRaw('owner_id, COUNT(*) AS n, SUM(first_response_at IS NULL) AS unattended')->groupBy('owner_id')->get()->keyBy(fn ($r) => (string) ($r->owner_id ?? ''));
        $overdue = DB::table('lead_tasks')->where('workspace_id', $ws)->where('status', 'open')->where('due_at', '<', $now->utc())
            ->selectRaw('owner_id, COUNT(*) AS n')->groupBy('owner_id')->pluck('n', 'owner_id');
        $tasksDone = DB::table('lead_tasks')->where('workspace_id', $ws)->where('status', 'done')->whereNotNull('done_by')->where($between('done_at'))
            ->selectRaw('done_by, COUNT(*) AS n')->groupBy('done_by')->pluck('n', 'done_by');
        $responses = [];
        foreach (BroughtLeads::newHere($leads()->where($between('created_at'))->whereNotNull('owner_id')->whereNotNull('first_response_at'))->limit(self::RESPONSES_MAX)
            ->get(['owner_id', DB::raw('TIMESTAMPDIFF(SECOND, created_at, first_response_at) AS s')]) as $r) {
            $responses[(string) $r->owner_id][] = max(0, (int) $r->s);
        }

        $members = self::members($ws);
        $ids = array_keys($members);
        foreach ([$created->keys(), $won->keys(), $money->keys(), $lost->keys(), $open->keys(), $overdue->keys(), $tasksDone->keys()] as $keys) {
            foreach ($keys as $id) {
                if ($id !== '' && $id !== null && ! in_array((string) $id, $ids, true)) {
                    $ids[] = (string) $id;
                }
            }
        }
        $names = User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
        $chat = $this->inbox->salesByPerson($workspace, $from, $to)['by'];
        $connected = ConnectedTime::byUser($ws, $ids, $from, $to->lessThan($now) ? $to : $now);

        $rows = [];
        foreach ($ids as $id) {
            $o = $open->get($id);
            $wonCount = (int) ($won[$id] ?? 0);
            $lostCount = (int) ($lost[$id] ?? 0);
            $row = [
                'id' => PrefixedId::encode(User::ID_PREFIX, $id),
                'name' => (string) ($names[$id] ?? ''),
                'member' => isset($members[$id]),
                'new_leads' => (int) ($created[$id] ?? 0),
                'won' => $wonCount,
                'won_value' => Decimal::of((string) ($money[$id] ?? '0')),
                'lost' => $lostCount,
                'close_rate' => $wonCount + $lostCount > 0 ? round($wonCount / ($wonCount + $lostCount), 4) : null,
                'open' => (int) ($o->n ?? 0),
                'unattended' => (int) ($o->unattended ?? 0),
                'overdue_tasks' => (int) ($overdue[$id] ?? 0),
                'tasks_done' => (int) ($tasksDone[$id] ?? 0),
                'first_response_median' => self::median($responses[$id] ?? []),
                'chat_sales' => ['orders' => $chat[$id]['orders'] ?? 0, 'revenue' => $chat[$id]['revenue'] ?? '0.00'],
                'connected_seconds' => $connected[$id] ?? 0,
            ];
            // Quien ya no está y no tiene nada en el periodo ni pendiente no se muestra.
            if (! $row['member'] && $row['won'] + $row['lost'] + $row['new_leads'] + $row['open'] + $row['overdue_tasks'] + $row['tasks_done'] === 0 && (float) $row['won_value'] <= 0) {
                continue;
            }
            $rows[] = $row;
        }
        usort($rows, fn (array $a, array $b) => [(float) $b['won_value'], $b['won'], $a['name']] <=> [(float) $a['won_value'], $a['won'], $b['name']]);

        $none = $open->get('');
        $noneWon = ['n' => (int) ($won[''] ?? 0), 'v' => Decimal::of((string) ($money[''] ?? '0'))];

        return [
            'from' => $from->toDateString(),
            'to' => $to->subSecond()->toDateString(),
            'currency' => $workspace->currency,
            'sellers' => $rows,
            'unassigned' => [
                'open' => (int) ($none->n ?? 0),
                'unattended' => (int) ($none->unattended ?? 0),
                'won' => $noneWon['n'],
                'won_value' => $noneWon['v'],
                'overdue_tasks' => (int) ($overdue[''] ?? 0),
            ],
            'totals' => self::totals($rows, $none, $noneWon, $overdue[''] ?? 0),
        ];
    }

    /**
     * Lo de todo el equipo, con lo que no tiene dueño: el dinero ganado, la tasa de cierre, lo sin atender y lo vencido.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array{n: int, v: string}  $noneWon
     * @return array<string, mixed>
     */
    private static function totals(array $rows, ?\stdClass $none, array $noneWon, int|string $noneOverdue): array
    {
        $won = $noneWon['n'];
        $lost = 0;
        $value = $noneWon['v'];
        $unattended = (int) ($none->unattended ?? 0);
        $overdue = (int) $noneOverdue;
        $chat = '0.00';
        foreach ($rows as $r) {
            $won += (int) $r['won'];
            $lost += (int) $r['lost'];
            $value = Decimal::add($value, (string) $r['won_value']);
            $unattended += (int) $r['unattended'];
            $overdue += (int) $r['overdue_tasks'];
            $chat = Decimal::add($chat, (string) $r['chat_sales']['revenue']);
        }

        return [
            'won' => $won,
            'won_value' => $value,
            'close_rate' => $won + $lost > 0 ? round($won / ($won + $lost), 4) : null,
            'unattended' => $unattended,
            'overdue_tasks' => $overdue,
            'chat_revenue' => $chat,
        ];
    }

    /**
     * Las personas del espacio de trabajo con un rol que usa leads.
     *
     * @return array<string, true>
     */
    public static function members(string $workspaceId): array
    {
        return array_fill_keys(LeadTeam::ids($workspaceId), true);
    }

    /**
     * @param  list<int>  $values
     */
    public static function median(array $values): ?int
    {
        $n = count($values);
        if ($n === 0) {
            return null;
        }
        sort($values);

        return $n % 2 === 1 ? $values[intdiv($n, 2)] : intdiv($values[$n / 2 - 1] + $values[$n / 2], 2);
    }
}
