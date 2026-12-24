<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Commerce\Models\Product;

/**
 * El nombre y la foto de lo que piden desde el catálogo de WhatsApp (0.80.0). Meta solo manda el ID que el negocio le puso a
 * cada producto en su catálogo (`product_retailer_id`), y eso depende de cómo lo subió: el SKU, el ID del producto en la tienda o
 * los dos juntos, como los arma el plugin de Facebook para WooCommerce (`{sku}_{id}` o `wc_post_id_{id}`). Si no hay un solo
 * producto que calce, el pedido se muestra con ese ID: mejor el código que un nombre equivocado.
 */
final class CatalogOrder
{
    /**
     * @param  array<string, mixed>  $order  lo que devolvió `SharedContent::order`
     * @return array<string, mixed>
     */
    public static function named(string $workspaceId, array $order): array
    {
        $items = is_array($order['items'] ?? null) ? $order['items'] : [];
        $products = self::products($workspaceId, array_map(fn (array $item): string => (string) $item['id'], $items));
        foreach ($items as $k => $item) {
            $found = $products[(string) $item['id']] ?? null;
            if ($found === null) {
                continue;
            }
            $name = trim((string) $found->getAttribute('name'));
            $image = (string) $found->getAttribute('image_url');
            $items[$k] = $item + ($name !== '' ? ['name' => mb_substr($name, 0, 200)] : []) + (str_starts_with($image, 'https://') ? ['image' => $image] : []);
        }

        return ['items' => $items] + $order;
    }

    /**
     * El producto de cada ID de Meta. Los que no calzan con uno solo no salen.
     *
     * @param  array<array-key, string>  $ids
     * @return array<string, Product>
     */
    public static function products(string $workspaceId, array $ids): array
    {
        $wanted = [];
        foreach ($ids as $id) {
            array_push($wanted, $id, self::postId($id));
        }
        $wanted = array_values(array_unique(array_filter($wanted, fn (?string $v) => $v !== null && $v !== '')));
        if ($wanted === []) {
            return [];
        }
        $products = Product::query()->where('workspace_id', $workspaceId)->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereIn('external_id', $wanted)->orWhereIn('sku', $wanted))->limit(500)->get();
        $out = [];
        foreach (array_unique($ids) as $id) {
            $found = $products->filter(fn (Product $p): bool => self::is($p, $id))->values();
            if ($found->count() === 1) {
                $out[$id] = $found->sole();
            }
        }

        return $out;
    }

    private static function is(Product $product, string $id): bool
    {
        $external = (string) $product->external_id;
        $sku = trim((string) $product->getAttribute('sku'));

        return $id === $external || $id === 'wc_post_id_'.$external || ($sku !== '' && ($id === $sku || $id === $sku.'_'.$external));
    }

    /** El ID de la tienda al final de «SKU_123» o «wc_post_id_123». */
    private static function postId(string $id): ?string
    {
        return preg_match('/_(\d{1,20})$/', $id, $m) === 1 ? $m[1] : null;
    }
}
