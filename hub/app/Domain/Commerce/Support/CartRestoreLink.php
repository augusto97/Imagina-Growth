<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use App\Domain\Commerce\Models\Cart;
use App\Domain\Identity\SiteToken;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;

/**
 * Enlace que reconstruye el carrito en el sitio (api-connector.md §6.1):
 * `https://tienda.co/?igr_cart=<payload>.<firma>`. El plugin lo verifica con el
 * secreto del sitio, sin llamar al hub. Lo usan los flujos de carrito abandonado
 * y reposición; el despachador lo envuelve después en un enlace rastreado.
 */
final class CartRestoreLink
{
    public static function for(Cart $cart, ?string $coupon = null, int $ttlDays = 7, string $mode = 'replace'): ?string
    {
        $site = Site::query()->find($cart->site_id);

        return $site === null ? null : self::forItems($site, (array) $cart->items, $coupon, $ttlDays, $mode, $cart->publicId());
    }

    /**
     * El mismo enlace con los productos elegidos, sin un carrito guardado detrás (0.16.0): el enlace para comprar que
     * arma el equipo en el chat y el agente con `create_checkout_link`. `cartRef` es el carrito del hub que el plugin
     * recuerda en la sesión para unir el pedido con él (opcional).
     *
     * @param  iterable<mixed>  $items  [{product_id, variation_id?, qty?}]
     */
    public static function forItems(Site $site, iterable $items, ?string $coupon = null, int $ttlDays = 7, string $mode = 'replace', ?string $cartRef = null): ?string
    {
        $clean = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! isset($item['product_id'])) {
                continue;
            }
            $clean[] = [
                'product_id' => (string) $item['product_id'],
                'variation_id' => isset($item['variation_id']) && $item['variation_id'] !== '' ? (string) $item['variation_id'] : null,
                'qty' => (float) ($item['qty'] ?? 1),
            ];
        }
        // Lo arma el plugin en la tienda: una web con la línea de código (0.95.0) no puede.
        if ($clean === [] || $site->url === null || $site->secret === null || ! $site->can(SiteCapabilities::ORDERS)) {
            return null;
        }
        // `typ` (0.67.0, G12): el plugin 0.1.23 no acepta como carrito un token de usuario o de pedido; uno anterior lo ignora.
        $token = SiteToken::sign($site->secret, array_filter([
            'typ' => 'cart',
            'site' => $site->publicId(),
            'cart' => $cartRef,
            'items' => $clean,
            'coupon' => $coupon,
            'mode' => $mode,
            'exp' => now()->addDays(max(1, $ttlDays))->getTimestamp(),
        ], fn ($v) => $v !== null));
        $base = rtrim((string) $site->url, '/').'/';

        return $base.'?igr_cart='.$token;
    }
}
