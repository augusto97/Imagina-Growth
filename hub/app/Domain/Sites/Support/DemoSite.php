<?php

declare(strict_types=1);

namespace App\Domain\Sites\Support;

use App\Domain\Sites\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * La tienda de la demo (`igr:seed-demo --validacion`, 0.59.0): no hay un WordPress detrás, así que los comandos que la
 * bandeja usa para vender en el chat se responden con el catálogo ya sincronizado, como lo haría el plugin. Así quien
 * prueba la demo manda la ficha de un producto, un cupón o un enlace de pago sin que se llame a nadie, igual que el
 * WhatsApp de demostración (`DemoDriver`). Solo un sitio con `settings.demo` y nunca en producción.
 */
final class DemoSite
{
    public const SETTING = 'demo';

    public static function is(Site $site): bool
    {
        return ! app()->isProduction() && ($site->settings[self::SETTING] ?? false) === true;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed> lo mismo que el campo `data` del plugin
     */
    public static function answer(Site $site, string $command, array $args): array
    {
        return match ($command) {
            'product.lookup' => ['products' => self::products($site, array_map('strval', array_values((array) ($args['ids'] ?? []))))],
            'coupon.create' => ['coupon_id' => 'demo-'.Str::lower((string) ($args['code'] ?? Str::random(8)))],
            'order.create_payment_link' => ['url' => rtrim($site->url, '/').'/finalizar-compra/pago-demo/'.Str::lower(Str::random(10)).'/'] + self::shipped($site, $args),
            'shipping.quote' => self::quote($site, $args),
            default => throw new RuntimeException(__('La tienda de demostración no responde «:cmd»: con una tienda conectada de verdad, sí.', ['cmd' => $command])),
        };
    }

    /**
     * Dos formas de envío de ejemplo para la demo (0.80.0), en la forma de `shipping.quote`.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private static function quote(Site $site, array $args): array
    {
        $address = (array) ($args['address'] ?? []);
        $items = 0.0;
        foreach ((array) ($args['items'] ?? []) as $item) {
            $id = (string) (((array) $item)['variation_id'] ?? '') ?: (string) (((array) $item)['product_id'] ?? '');
            $items += (float) DB::table('products')->where('site_id', $site->id)->where('external_id', $id)->value('price') * max(1, (int) (((array) $item)['qty'] ?? 1));
        }
        $missing = array_values(array_filter(['state', 'city'], fn (string $f) => trim((string) ($address[$f] ?? '')) === ''));
        $rate = fn (string $id, string $label, float $cost) => ['id' => $id, 'label' => $label, 'cost' => number_format($cost, 2, '.', ''), 'total' => number_format($items + $cost, 2, '.', '')];

        return [
            'needs_shipping' => true, 'currency' => $site->currency ?: 'COP', 'country' => 'CO', 'state' => (string) ($address['state'] ?? ''),
            'countries' => [['code' => 'CO', 'name' => 'Colombia']], 'states' => [],
            'fields' => ['state' => ['label' => __('Departamento'), 'required' => true], 'city' => ['label' => __('Ciudad'), 'required' => true]],
            'missing' => $missing,
            'rates' => $missing === [] ? [$rate('demo_rate:1', __('Envío nacional'), 12000), $rate('demo_pickup:2', __('Recoger en la tienda'), 0)] : [],
        ];
    }

    /**
     * Lo que agrega el envío a la respuesta de `order.create_payment_link`.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, string>
     */
    private static function shipped(Site $site, array $args): array
    {
        $shipping = (array) ($args['shipping'] ?? []);
        if ($shipping === []) {
            return [];
        }
        /** @var list<array{id: string, label: string, cost: string, total: string}> $rates */
        $rates = self::quote($site, ['items' => $args['items'] ?? [], 'address' => (array) ($shipping['address'] ?? [])])['rates'];
        $rate = array_column($rates, null, 'id')[(string) ($shipping['rate_id'] ?? '')]
            ?? throw new RuntimeException(__('Esa forma de envío ya no está disponible para la dirección. Vuelve a ver las tarifas.'));

        return ['total' => $rate['total'], 'shipping_total' => $rate['cost'], 'items_total' => number_format((float) $rate['total'] - (float) $rate['cost'], 2, '.', ''),
            'shipping_label' => $rate['label'], 'currency' => $site->currency ?: 'COP'];
    }

    /**
     * Los productos publicados del catálogo con sus opciones, en la forma de `product.lookup` (api-connector.md §6).
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    private static function products(Site $site, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $base = fn () => DB::table('products')->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)->whereNull('deleted_at');
        $variations = $base()->whereIn('parent_external_id', $ids)->get()->groupBy('parent_external_id');
        $out = [];
        foreach ($base()->whereIn('external_id', $ids)->where('status', 'publish')->get() as $p) {
            $out[] = [
                'id' => (string) $p->external_id,
                'name' => (string) $p->name,
                'sku' => $p->sku !== null && $p->sku !== '' ? (string) $p->sku : null,
                'price' => (string) $p->price,
                'regular_price' => $p->regular_price !== null ? (string) $p->regular_price : null,
                'sale_price' => $p->sale_price !== null ? (string) $p->sale_price : null,
                'stock_status' => (string) ($p->stock_status ?: 'instock'),
                'stock_qty' => $p->stock_qty !== null ? (int) $p->stock_qty : null,
                'url' => (string) $p->permalink,
                'needs_shipping' => true, // la tienda de la demo vende productos físicos (0.75.0)
                'image' => $p->image_url !== null && $p->image_url !== '' ? (string) $p->image_url : null,
                'variations' => ($variations[(string) $p->external_id] ?? collect())->map(fn (\stdClass $v) => [
                    'id' => (string) $v->external_id, 'attributes' => (object) [], 'price' => (string) $v->price,
                    'stock_status' => (string) ($v->stock_status ?: 'instock'), 'stock_qty' => $v->stock_qty !== null ? (int) $v->stock_qty : null, 'needs_shipping' => true,
                ])->values()->all(),
            ];
        }

        return $out;
    }
}
