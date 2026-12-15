<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Shipping;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderShipment;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Ramsey\Uuid\Uuid;

/**
 * **El** registro de un envío (0.49.0): la guía que dejó el plugin de seguimiento de la tienda (`shipment.updated`,
 * plugin 0.1.17) o, sin guía, el estado del pedido en WooCommerce (`ShippingSettings::fromOrderStatus`). Todo llega a la
 * misma fila de `order_shipments` (por pedido y número de guía) y el estado solo avanza (`ShipmentStatus::accepts`).
 *
 * Cada etapa que se avisa (`ShipmentStatus::NOTIFY`) emite `shipment.status_changed` **una vez** por envío (el
 * disparador del flujo 37), solo si: hay contacto y pedido, el cambio tiene menos de `FRESH_HOURS` horas (una novedad
 * vieja, una importación o un webhook atrasado no escriben), el pedido es de los últimos `ORDER_MAX_DAYS` días y no está
 * cancelado ni reembolsado, y no se avisó ya una etapa posterior.
 */
final class RecordShipment
{
    public const FRESH_HOURS = 48;

    public const ORDER_MAX_DAYS = 30;

    /** Cuántos cambios guarda la historia del envío. */
    public const HISTORY = 30;

    private const CLOSED_ORDER = ['cancelled', 'refunded', 'failed', 'trash'];

    public function __construct(private readonly HubEvents $events) {}

    /**
     * Una guía del plugin de la tienda (`shipment.updated`).
     *
     * @param  array<string, mixed>  $props
     */
    public function fromStore(Workspace $workspace, Site $site, array $props, ?string $contactId, CarbonInterface $at): ?OrderShipment
    {
        $status = (string) ($props['status'] ?? '');
        $key = OrderShipment::keyOf(is_string($props['tracking_number'] ?? null) ? $props['tracking_number'] : null);
        $external = is_scalar($props['order_id'] ?? null) ? (string) $props['order_id'] : '';
        if (! ShipmentStatus::valid($status) || $key === null || $external === '') {
            return null;
        }
        $order = Order::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('site_id', $site->id)
            ->where('external_id', $external)->first();

        return $this->locked($workspace->id, $key, function () use ($workspace, $site, $props, $contactId, $at, $status, $key, $external, $order): OrderShipment {
            $shipment = $this->query($workspace->id)->where('tracking_key', $key)
                ->where(fn ($q) => $order !== null
                    ? $q->where('order_id', $order->id)->orWhereNull('order_id')
                    : $q->where('order_external_id', $external)->where('site_id', $site->id))
                ->first()
                ?? ($order !== null ? $this->query($workspace->id)->where('order_id', $order->id)->where('source', 'status')->whereNull('tracking_key')->first() : null)
                ?? new OrderShipment(['workspace_id' => $workspace->id, 'source' => 'store', 'status' => 'created']);
            $shipment->fill(array_filter([
                'site_id' => $site->id,
                'order_id' => $order->id ?? $shipment->order_id,
                'order_external_id' => $external,
                'order_number' => is_string($props['number'] ?? null) ? $props['number'] : $shipment->order_number,
                'contact_id' => $order->contact_id ?? $contactId ?? $shipment->contact_id,
                'tracking_number' => (string) $props['tracking_number'],
                'tracking_key' => $key,
                'carrier' => is_string($props['carrier'] ?? null) ? $props['carrier'] : $shipment->carrier,
                'tracking_url' => is_string($props['tracking_url'] ?? null) ? $props['tracking_url'] : $shipment->tracking_url,
            ], fn ($v) => $v !== null));
            if ($shipment->source === 'status') {
                $shipment->source = 'store';
            }
            $detail = is_string($props['detail'] ?? null) ? $props['detail'] : null;
            $this->apply($workspace, $shipment, $status, $detail, $at, 'store');

            return $shipment;
        });
    }

    /**
     * El estado del pedido en WooCommerce (`order.status_changed`), cuando dice algo del envío.
     */
    public function fromOrderStatus(Workspace $workspace, Order $order, string $to, CarbonInterface $at): ?OrderShipment
    {
        $status = ShippingSettings::fromOrderStatus($workspace, $to);
        if ($status === null) {
            return null;
        }

        return $this->locked($workspace->id, 'ORDER:'.$order->id, function () use ($workspace, $order, $status, $at): OrderShipment {
            $tracked = $this->query($workspace->id)->where('order_id', $order->id)->where('source', '!=', 'status')->latest('updated_at')->first();
            if ($tracked !== null) {
                // La guía sabe más que el estado del pedido: solo cuenta la entrega.
                if ($status === 'delivered') {
                    $this->apply($workspace, $tracked, 'delivered', null, $at, 'status');
                }

                return $tracked;
            }
            $shipment = $this->query($workspace->id)->where('order_id', $order->id)->where('source', 'status')->first()
                ?? new OrderShipment([
                    'workspace_id' => $workspace->id, 'site_id' => $order->site_id, 'order_id' => $order->id,
                    'order_external_id' => $order->external_id, 'contact_id' => $order->contact_id, 'source' => 'status', 'status' => 'created',
                ]);
            $this->apply($workspace, $shipment, $status, null, $at, 'status');

            return $shipment;
        });
    }

    /**
     * Aplica un cambio de estado: historia, fechas y, si toca, el aviso.
     */
    private function apply(Workspace $workspace, OrderShipment $shipment, string $status, ?string $detail, CarbonInterface $at, string $source): void
    {
        $current = $shipment->exists ? $shipment->status : 'created';
        if (! ShipmentStatus::accepts($current, $status)) {
            if ($shipment->isDirty()) {
                $shipment->save();
            }

            return;
        }
        $changed = ! $shipment->exists || $current !== $status || $shipment->status_detail !== $detail;
        if ($changed) {
            $events = $shipment->events ?? [];
            $events[] = ['status' => $status, 'detail' => $detail, 'at' => CarbonImmutable::instance($at)->toIso8601String(), 'source' => $source];
            $shipment->events = array_slice($events, -self::HISTORY);
            $shipment->status = $status;
            $shipment->status_detail = $detail;
            if ($shipment->last_event_at === null || $at->greaterThan($shipment->last_event_at)) {
                $shipment->last_event_at = $at;
            }
            if ($shipment->shipped_at === null && in_array($status, ['shipped', 'in_transit', 'out_for_delivery', 'delivered'], true)) {
                $shipment->shipped_at = $at;
            }
            if ($status === 'delivered' && $shipment->delivered_at === null) {
                $shipment->delivered_at = $at;
            }
        }
        $shipment->save();
        // También sin cambio: la guía pudo llegar antes que el pedido y unirse a él con este cambio.
        $this->notify($workspace, $shipment, $at);
    }

    /** Emite `shipment.status_changed` si esta etapa no se avisó y se puede avisar. */
    private function notify(Workspace $workspace, OrderShipment $shipment, CarbonInterface $at): void
    {
        $as = ShipmentStatus::notifyAs($shipment->status);
        $notified = $shipment->notified ?? [];
        if ($as === null || isset($notified[$as]) || $shipment->contact_id === null || $at->lessThan(now()->subHours(self::FRESH_HOURS))) {
            return;
        }
        $later = match ($as) {
            'shipped' => ['out_for_delivery', 'delivered'],
            'out_for_delivery' => ['delivered'],
            default => [],
        };
        if (array_intersect($later, array_keys($notified)) !== []) {
            return;
        }
        // Sin la relación en caché: el pedido pudo unirse en este mismo cambio.
        $order = $shipment->order_id !== null
            ? Order::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->find($shipment->order_id) : null;
        if ($order === null || in_array($order->status, self::CLOSED_ORDER, true)
            || ($order->created_at !== null && $order->created_at->lessThan(now()->subDays(self::ORDER_MAX_DAYS)))) {
            return;
        }
        $notified[$as] = now()->toIso8601String();
        $shipment->notified = $notified;
        $shipment->save();
        $site = $shipment->site_id !== null
            ? Site::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->find($shipment->site_id) : null;
        $this->events->emit($workspace, 'shipment.status_changed', [
            'shipment_id' => $shipment->id,
            'order_id' => $shipment->order_external_id,
            'number' => $shipment->order_number ?? $shipment->order_external_id,
            'status' => $as,
            'carrier' => $shipment->carrier,
            'tracking_number' => $shipment->tracking_number,
            'tracking_url' => $shipment->tracking_url,
            'tracking_page' => ShipmentLink::url($shipment),
            'detail' => $shipment->status_detail,
            'source' => $shipment->source,
        ], $shipment->contact_id, $site, now(), Uuid::uuid5(Uuid::NAMESPACE_URL, 'igr:shipment:'.$shipment->id.':'.$as)->toString());
    }

    /** @return Builder<OrderShipment> */
    private function query(string $workspaceId): Builder
    {
        return OrderShipment::withoutWorkspaceScope()->where('workspace_id', $workspaceId);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function locked(string $workspaceId, string $key, callable $callback): mixed
    {
        return Cache::lock('ws:'.$workspaceId.':shipment:'.sha1($key), 10)->block(5, $callback);
    }
}
