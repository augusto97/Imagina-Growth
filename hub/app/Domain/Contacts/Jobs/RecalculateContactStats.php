<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Jobs;

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Support\Money\Decimal;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Recalcula los contadores de compra del contacto y el n.º de compra de cada
 * pedido (hub/CLAUDE.md §5: job con debounce de 5 s por contacto).
 *
 * Único hasta que empieza a procesarse: mientras espera, los pedidos nuevos del
 * mismo contacto no encolan otro; si llegan mientras corre, sí encolan uno
 * nuevo, así ningún pedido queda sin contar.
 *
 * El n.º de compra se escribe con un solo UPDATE por contacto (0.42.0, `ROW_NUMBER()` por fecha y luego por ID) y
 * solo en los pedidos cuyo número cambió: antes era un UPDATE por pedido en cada recálculo.
 */
final class RecalculateContactStats implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $uniqueFor = 60;

    public function __construct(public string $workspaceIdValue, public string $contactId)
    {
        $this->onQueue('projections');
    }

    public static function debounce(string $workspaceId, string $contactId): void
    {
        self::dispatch($workspaceId, $contactId)->delay(now()->addSeconds(5));
    }

    public function uniqueId(): string
    {
        return $this->contactId;
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(): void
    {
        $contact = Contact::query()->find($this->contactId);
        if ($contact === null) {
            return;
        }

        $orders = Order::query()
            ->where('contact_id', $contact->id)
            ->where('is_paid', true)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'created_at', 'total_ws', 'refunded', 'coupon_codes']);

        DB::transaction(function () use ($contact, $orders): void {
            Order::query()->where('contact_id', $contact->id)->where('is_paid', false)
                ->where(fn ($q) => $q->whereNotNull('order_index')->orWhere('is_first_order', true))
                ->update(['order_index' => null, 'is_first_order' => false]);
            self::numberPaidOrders((string) $contact->workspace_id, (string) $contact->id);

            $revenue = '0.00';
            $withCoupon = 0;
            $refunds = 0;
            $gaps = [];
            $previous = null;
            foreach ($orders as $order) {
                $revenue = Decimal::add($revenue, (string) ($order->total_ws ?? '0'));
                $withCoupon += empty($order->coupon_codes) ? 0 : 1;
                $refunds += Decimal::equals((string) $order->getAttribute('refunded'), '0') ? 0 : 1;
                if ($previous !== null) {
                    $gaps[] = $previous->diffInDays($order->created_at);
                }
                $previous = $order->created_at;
            }

            $count = $orders->count();
            $contact->forceFill([
                'orders_count' => $count,
                'revenue_total_ws' => $revenue,
                'aov_ws' => $count > 0 ? Decimal::div($revenue, $count) : '0.00',
                'first_order_at' => $orders->first()?->created_at,
                'last_order_at' => $orders->last()?->created_at,
                'avg_days_between_orders' => $gaps === [] ? null : round(array_sum($gaps) / count($gaps), 2),
                'refunds_count' => $refunds,
                'coupon_orders_ratio' => $count > 0 ? round($withCoupon / $count, 4) : null,
                'lifecycle_stage' => match (true) {
                    $count >= 2 => 'repeat',
                    $count === 1 => 'customer',
                    // Sin ninguna venta en pie (se canceló o se borró la única, 0.78.0) vuelve a ser un posible cliente.
                    $contact->lifecycle_stage === 'visitor', (int) $contact->orders_count > 0 && in_array($contact->lifecycle_stage, ['customer', 'repeat'], true) => 'lead',
                    default => $contact->lifecycle_stage,
                },
            ])->save();
        });
    }

    /**
     * N.º de compra de los pedidos pagados del contacto en un solo UPDATE, el mismo orden de la lectura de arriba
     * (fecha y luego ID). Solo escribe las filas que cambian: un recálculo sin pedidos nuevos no toca ninguna.
     */
    private static function numberPaidOrders(string $workspaceId, string $contactId): int
    {
        return DB::update(
            'UPDATE orders o
               JOIN (SELECT id, ROW_NUMBER() OVER (ORDER BY created_at, id) AS rn
                       FROM orders WHERE workspace_id = ? AND contact_id = ? AND is_paid = 1) r ON r.id = o.id
                SET o.order_index = r.rn, o.is_first_order = (r.rn = 1)
              WHERE o.workspace_id = ? AND NOT (o.order_index <=> r.rn AND o.is_first_order <=> (r.rn = 1))',
            [$workspaceId, $contactId, $workspaceId],
        );
    }
}
