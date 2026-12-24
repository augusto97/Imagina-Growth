<?php

declare(strict_types=1);

namespace App\Domain\Sites\Queries;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Projectors\OrderProjector;
use App\Domain\Sites\Models\Site;

/**
 * Los estados de pedido y los métodos de pago entre los que el dueño elige qué cuenta como venta (0.75.0): los que la
 * tienda informa con sus nombres (`capabilities.order_statuses` y `payment_methods`, en cada latido) más los que ya
 * aparecen en sus pedidos o están elegidos. Con un plugin sin actualizar salen solo de los pedidos y de las pasarelas.
 */
final class SiteOrderOptions
{
    /** Cómo se llaman las pasarelas de WooCommerce si la tienda no lo informó. */
    private const METHODS = ['cod' => 'Contra entrega', 'bacs' => 'Transferencia bancaria', 'cheque' => 'Cheque'];

    /** @return array{from_store: bool, statuses: list<array{id: string, name: string}>, methods: list<array{id: string, name: string}>} */
    public function for(Site $site): array
    {
        $capabilities = (array) ($site->capabilities ?? []);
        $settings = $site->effectiveSettings();
        $statuses = self::named($capabilities['order_statuses'] ?? null);
        $methods = self::named($capabilities['payment_methods'] ?? null);
        $fromStore = $statuses !== [];

        $seen = Order::query()->where('site_id', $site->id)->distinct()->pluck('status')->all();
        // Los estados de envío que cuentan de fábrica solo se ofrecen si la tienda los tiene.
        $chosen = $fromStore ? [] : ['processing', 'completed', 'on-hold'];
        foreach ([...$chosen, ...$seen, ...array_diff((array) ($site->settings['paid_statuses'] ?? []), (array) config('igr.site_defaults.paid_statuses'))] as $id) {
            $statuses[(string) $id] ??= self::statusName((string) $id);
        }
        $statuses = array_diff_key($statuses, array_flip(OrderProjector::VOID));

        $used = Order::query()->where('site_id', $site->id)->where('created_at', '>=', now()->subYear())->whereNotNull('payment_method_id')->where('payment_method_id', '<>', '')
            ->groupBy('payment_method_id')->selectRaw('payment_method_id AS id, MAX(payment_method_title) AS name')->toBase()->pluck('name', 'id')->all();
        foreach ($used as $id => $name) {
            $methods[(string) $id] ??= (string) $name !== '' ? (string) $name : (string) $id;
        }
        foreach ([...array_filter((array) ($capabilities['gateways'] ?? []), 'is_string'), ...array_diff([...(array) $settings['cod_gateways'], ...(array) $settings['offline_gateways']], ['cod', 'bacs', 'cheque'])] as $id) {
            $methods[(string) $id] ??= self::METHODS[(string) $id] ?? (string) $id;
        }

        return ['from_store' => $fromStore, 'statuses' => self::rows($statuses), 'methods' => self::rows($methods)];
    }

    /** Cómo se llama ese estado (sin `wc-`) en la tienda, para decírselo a una persona (0.87.0). */
    public static function label(Site $site, string $status): string
    {
        return self::named(((array) ($site->capabilities ?? []))['order_statuses'] ?? null)[$status] ?? self::statusName($status);
    }

    private static function statusName(string $id): string
    {
        return match ($id) {
            'pending' => __('Pendiente de pago'),
            'cancelled' => __('Cancelado'),
            'refunded' => __('Reembolsado'),
            'failed' => __('Fallido'),
            'processing' => __('Procesando'),
            'completed' => __('Completado'),
            'on-hold' => __('En espera'),
            'shipped' => __('Enviado'),
            'partial-shipped' => __('Enviado en parte'),
            'in-transit' => __('En camino'),
            'out-for-delivery' => __('En reparto'),
            'delivered' => __('Entregado'),
            default => ucfirst(str_replace(['-', '_'], ' ', $id)),
        };
    }

    /** @return array<string, string> */
    private static function named(mixed $map): array
    {
        $out = [];
        foreach (is_array($map) ? $map : [] as $id => $name) {
            if (is_string($name) && preg_match('/^[A-Za-z0-9_.:-]{1,100}$/', (string) $id) === 1) {
                $out[(string) $id] = mb_substr($name, 0, 120) !== '' ? mb_substr($name, 0, 120) : (string) $id;
            }
        }

        return array_slice($out, 0, 100, true);
    }

    /**
     * @param  array<string, string>  $map
     * @return list<array{id: string, name: string}>
     */
    private static function rows(array $map): array
    {
        return array_map(fn (string|int $id, string $name): array => ['id' => (string) $id, 'name' => $name], array_keys($map), array_values($map));
    }
}
