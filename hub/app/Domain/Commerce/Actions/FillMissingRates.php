<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Actions;

use App\Domain\Commerce\Projectors\FxConverter;
use App\Domain\Contacts\Jobs\RecalculateContactStats;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Los pedidos y carritos en otra moneda que se guardaron sin su valor en la moneda del negocio (vacío o en cero) porque
 * no había tasa (0.75.0): los convierte con la tasa del día en que se pagaron y rehace los totales de cada cliente. Los
 * que siguen sin tasa quedan como estaban y se cuentan aparte. Repetirlo no cambia lo que ya está bien. No toca
 * `updated_at` (es la última modificación en la tienda); `projected_at` sí, para que lo vean las sincronizaciones.
 */
final class FillMissingRates
{
    public function __construct(private readonly FxConverter $fx) {}

    /** @return array{orders: int, carts: int, missing: int} */
    public function handle(Workspace $workspace, int $batch = 500): array
    {
        $currency = strtoupper((string) $workspace->currency);
        $done = ['orders' => 0, 'carts' => 0, 'missing' => 0];
        if ($currency === '') {
            return $done;
        }
        $last = '';
        while (true) {
            $orders = DB::table('orders')->where('workspace_id', $workspace->id)->where('id', '>', $last)->where('currency', '<>', $currency)
                ->where('total', '>', 0)->where(fn ($q) => $q->whereNull('total_ws')->orWhere('total_ws', 0))
                ->orderBy('id')->limit($batch)
                ->get(['id', 'contact_id', 'is_paid', 'currency', 'total', 'refunded', 'shipping', 'tax', 'paid_at', 'created_at']);
            if ($orders->isEmpty()) {
                break;
            }
            $last = (string) $orders->last()->id;
            $costs = DB::table('order_items')->whereIn('order_id', $orders->pluck('id')->all())->groupBy('order_id')
                ->selectRaw('order_id, SUM(cost * qty) AS cost, SUM(cost IS NULL) AS unknown')->get()->keyBy('order_id');
            $contacts = [];
            foreach ($orders as $o) {
                $rate = $this->fx->rate((string) $o->currency, $currency, CarbonImmutable::parse((string) ($o->paid_at ?? $o->created_at ?? 'now'), 'UTC'));
                if ($rate === null) {
                    $done['missing']++;

                    continue;
                }
                $total = Decimal::mul((string) $o->total, $rate);
                $net = Decimal::sub(Decimal::sub(Decimal::sub((string) $o->total, (string) $o->refunded), (string) $o->shipping), (string) $o->tax);
                $cost = $costs->get($o->id);
                DB::table('orders')->where('workspace_id', $workspace->id)->where('id', $o->id)->update([
                    'total_ws' => $total,
                    'net_ws' => Decimal::mul($net, $rate),
                    'cost_ws' => $cost !== null && (int) $cost->unknown === 0 ? Decimal::mul((string) $cost->cost, $rate) : null,
                    'updated_at' => DB::raw('updated_at'),
                    'projected_at' => now(),
                ]);
                // El lead que se ganó con este pedido tomó su valor cuando todavía estaba en cero.
                DB::table('leads')->where('workspace_id', $workspace->id)->where('won_order_id', $o->id)
                    ->where(fn ($q) => $q->whereNull('value_ws')->orWhere('value_ws', 0))->update(['value_ws' => $total]);
                $done['orders']++;
                if ((bool) $o->is_paid && $o->contact_id !== null) {
                    $contacts[(string) $o->contact_id] = true;
                }
            }
            foreach (array_keys($contacts) as $contactId) {
                RecalculateContactStats::dispatch($workspace->id, (string) $contactId);
            }
        }
        $done['carts'] = $this->carts($workspace, $currency, $batch);

        return $done;
    }

    /** Los carritos sin tasa se guardaban con el monto de la otra moneda tal cual: se convierten o quedan en cero. */
    private function carts(Workspace $workspace, string $currency, int $batch): int
    {
        $fixed = 0;
        $last = '';
        while (true) {
            $carts = DB::table('carts')->where('workspace_id', $workspace->id)->where('id', '>', $last)->where('currency', '<>', $currency)
                ->where('subtotal', '>', 0)->where(fn ($q) => $q->whereColumn('subtotal_ws', 'subtotal')->orWhere('subtotal_ws', 0))
                ->orderBy('id')->limit($batch)->get(['id', 'currency', 'subtotal', 'subtotal_ws', 'last_activity_at', 'created_at']);
            if ($carts->isEmpty()) {
                return $fixed;
            }
            $last = (string) $carts->last()->id;
            foreach ($carts as $c) {
                $rate = $this->fx->rate((string) $c->currency, $currency, CarbonImmutable::parse((string) ($c->last_activity_at ?? $c->created_at ?? 'now'), 'UTC'));
                $amount = $rate === null ? '0.00' : Decimal::mul((string) $c->subtotal, $rate);
                if (Decimal::equals($amount, (string) $c->subtotal_ws)) {
                    continue;
                }
                DB::table('carts')->where('workspace_id', $workspace->id)->where('id', $c->id)->update(['subtotal_ws' => $amount, 'updated_at' => DB::raw('updated_at')]);
                $fixed++;
            }
        }
    }
}
