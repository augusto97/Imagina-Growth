<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Actions;

use App\Analytics\Ch;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Projectors\OrderProjector;
use App\Domain\Contacts\Jobs\RecalculateContactStats;
use App\Domain\Loyalty\Jobs\ProcessLoyaltyEvent;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Sheets\Exports\ExportEvents;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Vuelve a decidir qué pedidos guardados de una tienda cuentan como venta (0.75.0). Se usa en dos momentos:
 *
 * - Cuando el dueño cambia los estados pagados o los métodos contraentrega (`$before` = los ajustes de antes): un estado
 *   que se quitó deja de contar y uno que se agregó empieza a contar.
 * - Para recuperar las ventas que se perdieron cuando un pedido pagado pasó a «Enviado», «Entregado» o un estado propio de
 *   la tienda (`igr:orders:recover-paid`): vuelven los que están en un estado que hoy cuenta y los que la tienda ya había
 *   informado como pagados (`order.paid` en ClickHouse).
 *
 * Solo corrige la proyección: no emite `order.paid`, así que no manda otra vez la compra a Meta ni a Google, no reatribuye
 * ni dispara automatizaciones. Repetirlo no cambia lo que ya está bien.
 */
final class RecomputePaidOrders
{
    public function __construct(private readonly OrderProjector $projector) {}

    /**
     * @param  array<string, mixed>|null  $before  los ajustes efectivos anteriores del sitio; null si no cambiaron
     * @return array{paid: int, unpaid: int}
     */
    public function handle(Workspace $workspace, Site $site, ?array $before = null, int $batch = 500): array
    {
        $now = $site->effectiveSettings();
        $before ??= $now;
        $old = new Site;
        $old->forceFill(['settings' => $before]);
        $done = ['paid' => 0, 'unpaid' => 0];
        $last = '';
        while (true) {
            $orders = Order::query()->where('site_id', $site->id)->where('id', '>', $last)->orderBy('id')->limit($batch)
                ->get(['id', 'external_id', 'contact_id', 'status', 'is_paid', 'is_cod', 'is_offline_payment', 'paid_at', 'payment_method_id', 'created_at']);
            if ($orders->isEmpty()) {
                if (array_sum($done) > 0) {
                    ExportEvents::sales($workspace->id);
                }

                return $done;
            }
            $last = (string) $orders->last()->id;

            /** @var array<string, bool> $paid pedido => si hoy cuenta como venta */
            $paid = [];
            $lost = [];
            foreach ($orders as $o) {
                $method = (string) $o->getAttribute('payment_method_id');
                $isCod = $method !== '' && in_array($method, (array) $now['cod_gateways'], true);
                $wasCod = $method !== '' && in_array($method, (array) $before['cod_gateways'], true);
                $paid[$o->id] = match (true) {
                    $this->projector->isPaid($site, $o->status, $isCod) => true,
                    in_array($o->status, OrderProjector::VOID, true), $isCod !== $wasCod, $this->projector->isPaid($old, $o->status, $wasCod) => false,
                    default => $o->is_paid,
                };
                if (! $paid[$o->id] && ! $o->is_paid && $isCod === $wasCod && ! in_array($o->status, OrderProjector::VOID, true) && ! $this->projector->isPaid($old, $o->status, $wasCod)) {
                    $lost[] = $o->external_id;
                }
            }
            $gained = $orders->filter(fn (Order $o) => $paid[$o->id] && ! $o->is_paid)->pluck('external_id')->all();
            $reported = $this->reportedPaid($workspace, $site, array_values(array_unique([...$gained, ...$lost])));

            $contacts = [];
            $recovered = [];
            foreach ($orders as $o) {
                $method = (string) $o->getAttribute('payment_method_id');
                $isPaid = $paid[$o->id] || (in_array($o->external_id, $lost, true) && isset($reported[$o->external_id]));
                $change = array_filter([
                    'is_paid' => $isPaid,
                    'is_cod' => $method !== '' && in_array($method, (array) $now['cod_gateways'], true),
                    'is_offline_payment' => $method !== '' && in_array($method, (array) $now['offline_gateways'], true),
                ], fn (bool $v, string $k) => $v !== (bool) $o->getAttribute($k), ARRAY_FILTER_USE_BOTH);
                if ($change === []) {
                    continue;
                }
                if (array_key_exists('is_paid', $change)) {
                    $done[$isPaid ? 'paid' : 'unpaid']++;
                    if ($isPaid) {
                        // La fecha que informó la tienda; si no quedó, la del pedido (la más cercana al pago).
                        $change['paid_at'] = $o->paid_at ?? $reported[$o->external_id] ?? $o->created_at;
                        $change['pay_url'] = null;
                        $recovered[$o->id] = $o->external_id;
                    }
                    if ($o->contact_id !== null) {
                        $contacts[$o->contact_id] = true;
                    }
                }
                // `updated_at` es la última modificación en la tienda: no se toca.
                DB::table('orders')->where('workspace_id', $workspace->id)->where('id', $o->id)
                    ->update($change + ['updated_at' => DB::raw('updated_at'), 'projected_at' => now()]);
            }
            foreach (array_keys($contacts) as $contactId) {
                RecalculateContactStats::dispatch($workspace->id, (string) $contactId);
            }
            $this->restorePoints($workspace, $site, $recovered);
        }
    }

    /**
     * Los pedidos que la tienda ya informó como pagados y cuándo. Si ClickHouse no responde, siguen como estaban.
     *
     * @param  list<string>  $externalIds
     * @return array<string, CarbonImmutable>
     */
    private function reportedPaid(Workspace $workspace, Site $site, array $externalIds): array
    {
        $ids = array_filter($externalIds, fn (string $id) => preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1);
        if ($ids === []) {
            return [];
        }
        try {
            $rows = Ch::forWorkspace($workspace)->select(
                "SELECT order_id, toString(min(occurred_at)) AS at FROM events WHERE workspace_id = {workspace_id:UInt32} AND site_id = {site:UInt32} AND event = 'order.paid' AND order_id IN {ids:Array(String)} GROUP BY order_id",
                ['site' => $site->ch_id, 'ids' => "['".implode("','", $ids)."']"],
            );
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['order_id']] = CarbonImmutable::parse((string) $row['at'], 'UTC');
        }

        return $out;
    }

    /**
     * Los puntos y el cashback que se anularon por la venta perdida: el pedido se vuelve a procesar como pagado. Los que
     * nunca dieron puntos (el programa no existía) no los reciben ahora.
     *
     * @param  array<string, string>  $recovered  id => id externo
     */
    private function restorePoints(Workspace $workspace, Site $site, array $recovered): void
    {
        if ($recovered === []) {
            return;
        }
        $earned = LedgerEntry::query()->where('ref_type', 'order')->whereIn('ref_id', array_keys($recovered))->where('kind', 'points')->where('status', 'pending')->distinct()->pluck('ref_id');
        foreach ($earned as $id) {
            ProcessLoyaltyEvent::dispatch($workspace->id, $site->id, 'order.paid', null, ['order_id' => $recovered[(string) $id]]);
        }
    }
}
