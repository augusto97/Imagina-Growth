<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Shipping;

use App\Domain\Workspaces\Models\Workspace;

/**
 * Ajustes de los envíos (`workspaces.settings.shipping`, 0.49.0). Sin guía, el estado del pedido en WooCommerce también
 * cuenta: los estados propios de los plugins de envío (`STATUSES`) y, si el dueño lo dice, «Completado» como despachado o
 * como entregado (`completed_means`, apagado de fábrica: muchas tiendas completan el pedido al cobrarlo).
 */
final class ShippingSettings
{
    public const COMPLETED_MEANS = ['none', 'shipped', 'delivered'];

    /** Estados de pedido de los plugins de envío más usados (sin `wc-`) → el estado del envío. */
    public const STATUSES = [
        'shipped' => 'shipped', 'partial-shipped' => 'shipped', 'in-transit' => 'in_transit',
        'out-for-delivery' => 'out_for_delivery', 'delivered' => 'delivered',
    ];

    /** @return array{completed_means: string} */
    public static function of(Workspace $workspace): array
    {
        $settings = (array) ($workspace->settings ?? []);

        return self::normalize(is_array($settings['shipping'] ?? null) ? $settings['shipping'] : []);
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array{completed_means: string}
     */
    public static function normalize(array $value): array
    {
        $means = $value['completed_means'] ?? 'none';

        return ['completed_means' => in_array($means, self::COMPLETED_MEANS, true) ? (string) $means : 'none'];
    }

    /** El estado del envío que dice el estado del pedido (`to`, sin `wc-`), o null. */
    public static function fromOrderStatus(Workspace $workspace, string $status): ?string
    {
        $status = str_starts_with($status, 'wc-') ? substr($status, 3) : $status;
        if ($status === 'completed') {
            $means = self::of($workspace)['completed_means'];

            return $means === 'none' ? null : $means;
        }

        return self::STATUSES[$status] ?? null;
    }
}
