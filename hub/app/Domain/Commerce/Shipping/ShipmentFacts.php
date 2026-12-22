<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Shipping;

use App\Domain\Commerce\Models\OrderShipment;
use Illuminate\Support\Collection;

/**
 * Lo que se dice de un envío fuera de la página pública (0.49.0): el agente con IA (`get_order_status` → `shipment`) y el
 * perfil del chat (`InboxQuery::panel` → `orders[].shipment`). El último envío de cada pedido, con el estado en palabras,
 * la transportadora, la guía, la página «sigue tu envío» y la novedad solo si la hay. Sin datos personales.
 */
final class ShipmentFacts
{
    /**
     * El envío de un pedido por el número que ve el cliente, en un sitio; null si no hay. El ID de la tienda solo vale si el
     * envío no trae número (0.78.0): con numeración propia, el «1005» de una persona puede ser el ID del pedido de otra.
     *
     * @return array{status: string, status_label: string, carrier: string|null, tracking_number: string|null, tracking_page: string, carrier_url: string|null, detail: string|null, updated_at: string|null, delivered_at: string|null}|null
     */
    public static function forOrderNumber(string $workspaceId, string $siteId, string $number): ?array
    {
        if ($number === '') {
            return null;
        }
        $shipment = OrderShipment::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('site_id', $siteId)
            ->where(fn ($q) => $q->where('order_number', $number)->orWhere(fn ($q) => $q->whereNull('order_number')->where('order_external_id', $number)))
            ->orderByDesc('updated_at')->first();

        return $shipment !== null ? self::of($shipment) : null;
    }

    /**
     * El último envío de cada pedido, en una consulta.
     *
     * @param  list<string>  $orderIds
     * @return array<string, array<string, mixed>> por ID interno del pedido
     */
    public static function forOrders(string $workspaceId, array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        /** @var Collection<int, OrderShipment> $rows */
        $rows = OrderShipment::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('order_id', $orderIds)
            ->orderByDesc('updated_at')->get();
        $out = [];
        foreach ($rows as $row) {
            $id = (string) $row->order_id;
            if (! isset($out[$id])) {
                $out[$id] = self::of($row);
            }
        }

        return $out;
    }

    /** @return array{status: string, status_label: string, carrier: string|null, tracking_number: string|null, tracking_page: string, carrier_url: string|null, detail: string|null, updated_at: string|null, delivered_at: string|null} */
    public static function of(OrderShipment $shipment): array
    {
        $url = is_string($shipment->tracking_url) && str_starts_with($shipment->tracking_url, 'https://') ? $shipment->tracking_url : null;

        return [
            'status' => $shipment->status,
            'status_label' => ShipmentStatus::words($shipment->status),
            'carrier' => $shipment->carrier,
            'tracking_number' => $shipment->tracking_number,
            'tracking_page' => ShipmentLink::url($shipment),
            'carrier_url' => $url,
            'detail' => $shipment->status === 'exception' ? $shipment->status_detail : null,
            'updated_at' => ($shipment->last_event_at ?? $shipment->updated_at)?->toIso8601String(),
            'delivered_at' => $shipment->delivered_at?->toIso8601String(),
        ];
    }
}
