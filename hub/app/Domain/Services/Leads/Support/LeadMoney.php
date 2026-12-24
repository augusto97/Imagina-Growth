<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use App\Domain\Services\Leads\Models\Lead;
use App\Support\Money\Decimal;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cuánto vendió un lead ganado y cuándo (0.85.0, docs/diseno/anticipos-citas.md §5.3): la única regla del dinero de los leads.
 *
 * - **Lo ganó un pago** (`won_by_payment`): cuenta lo que ya pagó, cada pago en su fecha. Un anticipo de $150.000 de un negocio de
 *   $500.000 suma $150.000, y el resto suma cuando entra. `value_ws` sigue diciendo de cuánto es el negocio.
 * - **Lo ganó el equipo:** cuenta su valor el día en que lo ganó, y lo que pague después es parte de esa venta. Así un mes cerrado no
 *   cambia porque alguien pague más tarde.
 * - **Lo ganó un pedido:** aquí también cuenta con su valor; las ventas del negocio (`MoneyGenerated`) lo suman como pedido.
 *
 * Para «cuánto entró en este periodo», `entries`; para «cuánto vendió este lead», `SOLD`. Las ventas del negocio salen de
 * `MoneyGenerated`, que reparte igual.
 */
final class LeadMoney
{
    /**
     * Lo que vendió cada lead ganado (de la tabla `leads`), para sumarlo o mostrarlo. Con el índice fijo: con las estadísticas de la tabla
     * atrasadas, la base de datos leía todos los cobros del negocio por cada lead (minutos en vez de 0,3 s con 30.000 ganados).
     */
    public const SOLD = '(CASE WHEN leads.won_by_payment = 1 THEN (SELECT COALESCE(SUM(lm.paid_amount), 0) FROM payment_links lm '
        .'FORCE INDEX (payment_links_ws_lead_idx) WHERE lm.workspace_id = leads.workspace_id '
        ."AND lm.lead_id = leads.id AND lm.status = 'paid' AND lm.counts_in = 'lead') ELSE COALESCE(leads.value_ws, 0) END)";

    /**
     * Las entradas de dinero de los leads del periodo, con su lead (alias `leads`, para poder filtrar por embudo, responsable u
     * origen): `money.at` es cuándo y `money.amount` cuánto. Una fila por cada lead que ganó el equipo y una por cada pago de los
     * que ganó un pago. Cuántos se ganaron se cuenta por `won_at`, no aquí.
     *
     * @param  (Closure(Builder): mixed)|null  $only  los filtros del lead, para leer solo esos
     */
    public static function entries(string $workspaceId, CarbonInterface $from, CarbonInterface $to, ?Closure $only = null): Builder
    {
        [$since, $until] = [$from->toImmutable()->utc(), $to->toImmutable()->utc()];
        $only ??= fn (Builder $q): Builder => $q;
        // Lo que ganó en otro programa antes de llegar aquí no es una venta de aquí (0.92.0, `BroughtLeads`).
        $team = BroughtLeads::wonHere(DB::table('leads')->where('leads.workspace_id', $workspaceId)->where('leads.won_by_payment', false))
            ->where('leads.won_at', '>=', $since)->where('leads.won_at', '<', $until)
            ->tap(fn (Builder $q) => $only($q))
            ->selectRaw('leads.id AS lead_id, leads.won_at AS at, COALESCE(leads.value_ws, 0) AS amount');
        $paid = DB::table('payment_links as p')->join('leads', fn ($j) => $j->on('leads.id', '=', 'p.lead_id')->on('leads.workspace_id', '=', 'p.workspace_id'))
            ->where('p.workspace_id', $workspaceId)->where('p.status', 'paid')->where('p.counts_in', 'lead')
            ->where('p.paid_at', '>=', $since)->where('p.paid_at', '<', $until)
            ->whereNotNull('leads.won_at')->where('leads.won_by_payment', true)
            ->tap(fn (Builder $q) => $only($q))
            ->selectRaw('leads.id AS lead_id, p.paid_at AS at, COALESCE(p.paid_amount, 0) AS amount');

        return DB::query()->fromSub($team->unionAll($paid), 'money')
            ->join('leads', fn ($j) => $j->on('leads.id', '=', 'money.lead_id')->where('leads.workspace_id', $workspaceId));
    }

    /**
     * Lo que ha pagado cada uno de estos leads por los cobros que cuentan en él.
     *
     * @param  list<string>  $leadIds
     * @return array<string, string>
     */
    public static function paid(string $workspaceId, array $leadIds): array
    {
        if ($leadIds === []) {
            return [];
        }

        return DB::table('payment_links')->where('workspace_id', $workspaceId)->whereIn('lead_id', $leadIds)->where('status', 'paid')->where('counts_in', 'lead')
            ->groupBy('lead_id')->selectRaw('lead_id, COALESCE(SUM(paid_amount), 0) AS paid')->pluck('paid', 'lead_id')->map(fn ($v) => Decimal::of((string) $v))->all();
    }

    /**
     * Lo que ya pagó un lead ganado, si el valor que le quieren poner queda por debajo; null si se puede. Vale para la ficha, la API e
     * Imagina Base.
     */
    public static function paidOver(Lead $lead, ?string $value): ?string
    {
        $paid = $lead->won_at !== null && $lead->won_order_id === null ? PastSale::paidByLinks($lead) : null;

        return $paid !== null && (float) $paid > (float) ($value ?? 0) ? $paid : null;
    }
}
