<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use App\Domain\Commerce\Models\Order;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Queries\SiteOrderOptions;
use Illuminate\Support\Collection;

/**
 * Cómo se llama el estado de un pedido cuando sale de la app (0.90.0): en Imagina Base y en una hoja de Google.
 *
 * Los de WooCommerce van con nuestras palabras; uno propio de la tienda, con el nombre que ella le puso. `trash` es interno y
 * quiere decir dos cosas: la tienda borró el pedido, o es de una tienda que el negocio quitó de sus ventas
 * (`Sites\Sales\RecountSiteSales`, que guarda el estado de antes en `excluded_status`).
 */
final class OrderStatusWords
{
    /** @param Collection<string, Site> $sites */
    private function __construct(private readonly Collection $sites) {}

    /** @param Collection<int, Order> $orders */
    public static function for(Collection $orders): self
    {
        $own = $orders->filter(fn (Order $order): bool => $order->status !== 'trash' && self::known($order->status) === null);

        return new self($own->isEmpty() ? new Collection : Site::query()->whereIn('id', $own->pluck('site_id')->unique()->all())->get()->keyBy('id'));
    }

    public function of(Order $order): ?string
    {
        $status = (string) $order->status;
        if ($status === '') {
            return null;
        }
        if ($status === 'trash') {
            return $order->getAttribute('excluded_status') === null ? (string) __('Borrado en la tienda') : (string) __('No cuenta en tus ventas');
        }
        $site = $this->sites->get((string) $order->site_id);

        return self::known($status) ?? ($site !== null ? SiteOrderOptions::label($site, $status) : $status);
    }

    private static function known(string $status): ?string
    {
        $key = 'imagina_base.order_status.'.$status;
        $word = __($key);

        return is_string($word) && $word !== $key ? $word : null;
    }
}
