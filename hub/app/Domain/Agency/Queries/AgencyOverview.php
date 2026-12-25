<?php

declare(strict_types=1);

namespace App\Domain\Agency\Queries;

use App\Domain\Agency\Alerts\AgencyAlerts;
use App\Domain\Agency\Support\ClientFigures;
use App\Domain\Agency\Support\ClientHealth;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Tablero de la agencia (M22): cada cliente con la salud de la conexión, el
 * dinero generado este mes frente al anterior, los hallazgos críticos, el uso
 * frente al plan y el estado de facturación. Solo de las cuentas que se le pasan
 * (las de la persona, `AgencyAccess::accounts`).
 *
 * Desde la 0.31.0 (A4) cada cliente trae también cómo van sus conversaciones
 * (`ClientConversations`: WhatsApp, el agente, los chats que esperan a una
 * persona, el asistente de bienvenida y las ventas desde conversaciones del mes)
 * y un estado (`ClientHealth::state`) que pone las conversaciones primero; la
 * lista sale ordenada por urgencia (`ClientHealth::compare`). Desde la 0.87.0, también `fallen`: lo que se le cayó, con las mismas
 * palabras del aviso a la agencia (`AgencyAlerts`).
 *
 * Desde la 0.84.0 (P17) cuesta lo mismo con 2 clientes que con 50: lo que cambia de un momento a otro se lee de todos a la vez y
 * lo que pesa (el dinero, el plan, la IA) sale de `ClientFigures`. Un cliente que aún no se ha calculado llega con `pending` y
 * sin cifras (`failed` si no se pudo); `refreshing` le dice a la pantalla que vuelva a preguntar.
 *
 * @phpstan-import-type Figures from ClientFigures
 */
final class AgencyOverview
{
    public function __construct(
        private readonly ClientFigures $figures,
        private readonly ClientConversations $conversations,
    ) {}

    /**
     * @param  list<string>  $accountIds
     * @param  bool  $partial  la pantalla sabe mostrar clientes por calcular
     * @return array{accounts: list<array<string, mixed>>, clients: list<array<string, mixed>>, totals: array<string, mixed>, refreshing: bool}
     */
    public function handle(array $accountIds, bool $partial = false): array
    {
        $accounts = Account::query()->whereIn('id', $accountIds)->get()->keyBy('id');
        $clients = [];
        $totals = ['clients' => 0, 'money_by_currency' => [], 'critical_insights' => 0, 'disconnected' => 0, 'over_limit' => 0, 'needs_attention' => 0, 'waiting' => 0, 'pending' => 0];
        $workspaces = Workspace::query()->whereIn('account_id', $accountIds)->orderBy('name')->get();
        $ids = array_values($workspaces->map(fn (Workspace $w) => (string) $w->id)->all());
        ['rows' => $figures, 'failed' => $failed, 'refreshing' => $refreshing] = $this->figures->forWorkspaces($workspaces->all(), wait: ! $partial);
        $conversations = $this->conversations->forWorkspaces($workspaces->all(), $figures);
        // El de cada cliente (0.81.0): uno que se pasó del volumen no pinta a los demás de la agencia.
        $billing = BillingStatus::forWorkspaces($ids);
        $sites = DB::table('sites')->whereIn('workspace_id', $ids)->whereNull('removed_at')->get(['workspace_id', 'status', 'last_event_at', 'platform', 'install'])->groupBy('workspace_id');
        $critical = DB::table('insights')->whereIn('workspace_id', $ids)->where('severity', 'critical')->whereIn('status', ['new', 'seen'])
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))
            ->groupBy('workspace_id')->selectRaw('workspace_id, COUNT(*) AS n')->pluck('n', 'workspace_id');
        $down = AgencyAlerts::ongoing($ids);
        $used = $this->used($workspaces);
        $keys = [];
        foreach ($workspaces as $ws) {
            $account = $accounts->get($ws->account_id);
            $mine = $figures[$ws->id] ?? null;
            $web = $sites->get($ws->id) ?? collect();
            $health = $this->health($web);
            $chats = $conversations[$ws->id];
            $fallen = ClientHealth::fallen($down[$ws->id] ?? [], $chats);
            $state = ClientHealth::state($chats, $health, $fallen);
            $usage = $this->usage($mine, $used[$ws->id] ?? null, $web->contains(fn (stdClass $s): bool => in_array(SiteCapabilities::ORDERS, SiteCapabilities::from((string) $s->install, (string) $s->platform), true)) ? 'orders' : 'contacts');
            $insights = (int) ($critical[$ws->id] ?? 0);
            $clients[] = [
                'id' => $ws->publicId(),
                'name' => $ws->name,
                'account' => $account !== null ? ['id' => $account->publicId(), 'name' => $account->name] : null,
                'country' => $ws->country,
                'currency' => $ws->currency,
                'pending' => $mine === null,
                'failed' => $mine === null && in_array((string) $ws->id, $failed, true),
                'health' => $health,
                'money' => $mine['money'] ?? null,
                'visits' => $mine['visits'] ?? null, // sus citas del mes (0.94.0)
                'critical_insights' => $insights,
                'usage' => $usage,
                'billing' => $billing[(string) $ws->id],
                'conversations' => $chats,
                'fallen' => $fallen,
                'state' => $state,
            ];
            $keys[] = ClientHealth::sortKey($state, $chats['waiting'], $ws->name);
            $totals['clients']++;
            if ($mine !== null) {
                $cur = (string) $mine['money']['currency'];
                $totals['money_by_currency'][$cur] = round(($totals['money_by_currency'][$cur] ?? 0) + (float) $mine['money']['total'], 2);
            }
            $totals['pending'] += $mine === null ? 1 : 0;
            $totals['critical_insights'] += $insights;
            $totals['disconnected'] += $health['status'] === 'disconnected' ? 1 : 0;
            $totals['over_limit'] += ($usage['pct'] ?? 0) >= 100 ? 1 : 0;
            $totals['needs_attention'] += $state['level'] !== 'ok' ? 1 : 0;
            $totals['waiting'] += $chats['waiting']['count'];
        }
        // Por urgencia (A4): las conversaciones primero.
        $order = array_keys($clients);
        usort($order, fn (int $x, int $y) => ClientHealth::compare($keys[$x], $keys[$y]));
        $clients = array_map(fn (int $i) => $clients[$i], $order);

        return [
            'accounts' => array_values($accounts->map(fn (Account $a) => ['id' => $a->publicId(), 'name' => $a->name, 'billing_status' => $a->getAttribute('billing_status')])->all()),
            'clients' => $clients,
            'totals' => $totals,
            'refreshing' => $refreshing,
        ];
    }

    /**
     * @param  Collection<int, stdClass>  $sites
     * @return array{status: string, sites: int, connected: int, last_event_at: string|null, minutes_since_event: int|null}
     */
    private function health(Collection $sites): array
    {
        $connected = $sites->where('status', 'connected')->count();
        $degraded = $sites->where('status', 'degraded')->count();
        $last = $sites->max('last_event_at');
        $minutes = $last !== null ? (int) CarbonImmutable::parse((string) $last)->diffInMinutes(now(), true) : null;
        $status = match (true) {
            $sites->isEmpty() => 'no_sites',
            $connected === 0 && $degraded === 0 => 'disconnected',
            $degraded > 0 || ($minutes !== null && $minutes > 24 * 60) => 'degraded',
            default => 'healthy',
        };

        return ['status' => $status, 'sites' => $sites->count(), 'connected' => $connected, 'last_event_at' => self::iso($last), 'minutes_since_event' => $minutes];
    }

    /**
     * Lo que va del mes de cada uno, en una consulta (el mes es el de su zona horaria).
     *
     * @param  Collection<int, Workspace>  $workspaces
     * @return array<string, stdClass>
     */
    private function used(Collection $workspaces): array
    {
        $periods = $workspaces->mapWithKeys(fn (Workspace $ws): array => [(string) $ws->id => now($ws->timezone ?: 'America/Bogota')->format('Y-m')])->all();
        $out = [];
        foreach ($periods === [] ? [] : DB::table('usage_counters')->whereIn('workspace_id', array_keys($periods))->whereIn('period', array_values(array_unique($periods)))->get() as $row) {
            if ($row->period === $periods[$row->workspace_id]) {
                $out[(string) $row->workspace_id] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  Figures|null  $figures
     * @param  'orders'|'contacts'  $metric
     * @return array{plan: string|null, metric: string, used: int|null, limit: int|null, pct: float|null}
     */
    private function usage(?array $figures, ?stdClass $row, string $metric): array
    {
        $limit = $figures['limits'][$metric] ?? null;
        $used = $row !== null ? (int) ($row->{$metric} ?? 0) : null;

        return ['plan' => $figures['plan'] ?? null, 'metric' => $metric, 'used' => $used, 'limit' => $limit,
            'pct' => $used !== null && $limit !== null && $limit > 0 ? round($used / $limit * 100, 1) : null];
    }

    private static function iso(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value)->toIso8601String();
    }
}
