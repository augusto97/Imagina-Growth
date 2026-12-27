<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Queries\SiteOrderOptions;
use App\Domain\Sites\Support\SiteCapabilities;
use Illuminate\Support\Facades\Cache;

/**
 * Las formas de pago y los estados de pedido de las tiendas del espacio de trabajo, con su nombre, para filtrar en palabras
 * (0.81.0). Salen de lo que informa cada tienda y de sus pedidos (`SiteOrderOptions`), más los estados que no son una venta.
 */
final class OrderFilterOptions
{
    private const TTL = 600;

    /** @return array{payment_methods: list<array{id: string, name: string}>, order_statuses: list<array{id: string, name: string}>} */
    public static function cached(string $workspaceId): array
    {
        return Cache::remember('ws:'.$workspaceId.':flows:order_filter_options', self::TTL, fn () => self::for($workspaceId));
    }

    /** @return array{payment_methods: list<array{id: string, name: string}>, order_statuses: list<array{id: string, name: string}>} */
    public static function for(string $workspaceId): array
    {
        $methods = $statuses = [];
        $query = app(SiteOrderOptions::class);
        // Con varias tiendas, el nombre es el de una que lo informó; las demás solo completan.
        $stores = Site::query()->where('workspace_id', $workspaceId)->whereCan(SiteCapabilities::ORDERS)->get()->map(fn (Site $site) => $query->for($site))->sortByDesc('from_store');
        foreach ($stores as $options) {
            foreach ($options['methods'] as $m) {
                $methods[$m['id']] ??= $m;
            }
            foreach ($options['statuses'] as $s) {
                $statuses[$s['id']] ??= $s;
            }
        }
        if ($statuses !== []) {
            foreach (['pending' => __('Pendiente de pago'), 'cancelled' => __('Cancelado'), 'refunded' => __('Reembolsado'), 'failed' => __('Pago fallido')] as $id => $name) {
                $statuses[$id] ??= ['id' => $id, 'name' => (string) $name];
            }
        }

        return ['payment_methods' => array_values($methods), 'order_statuses' => array_values($statuses)];
    }
}
