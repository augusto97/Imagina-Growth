<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Watches;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Projectors\OrderProjector;
use App\Domain\Commerce\Shipping\ShippingSettings;
use App\Domain\Commerce\Support\OrderProps;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Un pedido pagado que sigue sin salir (0.93.0). Cuenta desde que se pagó. Sale cuando tiene un envío despachado (una guía creada no es un
 * envío: el paquete sigue en la bodega) o cuando la tienda lo pone en un estado de envío o en «Completado». No espera el que se devolvió
 * completo, el que no se envía (un curso, un servicio, lo que recogen en el local) ni el que no se sabe si se envía.
 */
final class OrderNotShipped implements WatchedMoment
{
    public const KEY = 'order_not_shipped';

    /** Un pedido de hace más días que estos y sin despachar es uno que nadie cerró en la tienda, no uno que el cliente espera. */
    private const OLDEST_DAYS = 120;

    public function key(): string
    {
        return self::KEY;
    }

    public function subject(): string
    {
        return 'order';
    }

    public function direction(): string
    {
        return self::AFTER;
    }

    public function span(): array
    {
        return ['units' => ['hours', 'days'], 'min' => 3600, 'max' => 30 * 86400, 'value' => 2, 'unit' => 'days'];
    }

    public function businessHours(): bool
    {
        return true;
    }

    /** A quien le han hecho un pedido con envío. */
    public function available(Workspace $workspace): bool
    {
        return Order::query()->where('created_at', '>=', now()->subDays(self::OLDEST_DAYS))->where('needs_shipping', true)->exists();
    }

    /** `cod`: también los de contraentrega, que se pagan al recibirlos; cuentan desde que se hicieron. */
    public function settings(Workspace $workspace, array $raw, array &$errors): array
    {
        return ['cod' => (bool) ($raw['cod'] ?? false)];
    }

    public function choices(Workspace $workspace): array
    {
        return [];
    }

    public function alongside(Workspace $workspace): array
    {
        return [];
    }

    public function data(): array
    {
        return ['pedido'];
    }

    public function like(): string
    {
        return 'order.paid';
    }

    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
    {
        $cod = (bool) ($settings['cod'] ?? false);
        $query = DB::table('orders')->where('orders.workspace_id', $workspace->id)->where('orders.created_at', '>=', now()->subDays(self::OLDEST_DAYS))
            ->where('orders.needs_shipping', true)->whereNotNull('orders.contact_id')
            ->whereNotIn('orders.status', [...OrderProjector::VOID, 'completed', ...array_keys(ShippingSettings::STATUSES)])
            ->where(fn (Builder $q) => $q->where('orders.refunded', '<=', 0)->orWhereColumn('orders.refunded', '<', 'orders.total'))
            // Uno en contraentrega que está en espera lo tiene frenado la tienda: falta que lo confirmen.
            ->where(fn (Builder $q) => $q->where('orders.is_paid', true)->when($cod, fn (Builder $c) => $c->orWhere(fn (Builder $w) => $w->where('orders.is_cod', true)->where('orders.status', '<>', 'on-hold'))))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('order_shipments')->whereColumn('order_shipments.workspace_id', 'orders.workspace_id')->whereColumn('order_shipments.order_id', 'orders.id')
                ->whereNotIn('order_shipments.status', ['created', 'canceled']));
        ContactRelationship::onlyBusiness($query, 'orders.contact_id');
        if ($only !== null) {
            $query->whereIn('orders.id', $only);
        }

        return $query->select(['orders.id as thing_id', 'orders.contact_id'])
            ->selectRaw('CASE WHEN orders.is_paid = 1 THEN COALESCE(orders.paid_at, orders.created_at) ELSE orders.created_at END AS since, NULL AS born')->addSelect('orders.site_id');
    }

    public function props(Workspace $workspace, array $ids): array
    {
        return OrderProps::of(Order::query()->whereKey($ids)->get());
    }

    public function words(string $time): string
    {
        return __('un pedido pagado lleve :time sin salir', ['time' => $time]);
    }

    public function why(string $time): string
    {
        return __('El pedido llevaba :time sin salir', ['time' => $time]);
    }

    public function ended(Workspace $workspace, string $thing, CarbonImmutable $since): ?array
    {
        $row = DB::table('orders')->where('workspace_id', $workspace->id)->where('id', $thing)->first(['status', 'refunded', 'total']);
        if ($row === null) {
            return null;
        }
        $sent = DB::table('order_shipments')->where('workspace_id', $workspace->id)->where('order_id', $thing)->whereNotIn('status', ['created', 'canceled'])->min('shipped_at');

        return match (true) {
            in_array($row->status, OrderProjector::VOID, true) || ($row->refunded > 0 && $row->refunded >= $row->total) => ['order_cancelled', null],
            default => ['shipped', is_string($sent) ? $sent : null],
        };
    }
}
