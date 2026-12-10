<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Commerce\Models\Product;
use App\Support\Money\Decimal;

/**
 * Productos con foto (0.27.0, revisión de módulos C3): **la** forma de los mensajes que salen al mandar productos desde
 * la bandeja (`SendInboxMessage`, tipo `products`) o desde el agente (`send_product_photos`).
 *
 * - Hasta `MAX` productos a la vez.
 * - Si el proveedor manda imágenes (`ChannelCapabilities::sends('image')`), cada producto sale como su foto con un pie:
 *   nombre, precio (y el de antes si está en oferta), «Agotado por ahora» si no hay, y el enlace (el despachador lo
 *   cambia por el rastreado). Un producto sin foto https sale como texto con ese mismo pie.
 * - Si no manda imágenes (Zender, Messenger, Instagram, el chat de la web), un solo texto con todos, como antes.
 *
 * Un producto es `{id, name, price, regular_price, sale_price, stock_status, url, image}`: lo que devuelve
 * `product.lookup` (api-connector.md §6) o `fromCatalog()` con el catálogo sincronizado.
 */
final class ProductPhotos
{
    public const MAX = 3;

    /**
     * @param  list<array<string, mixed>>  $products
     * @return list<array{text: string, media?: array{type: string, url: string}}> el `context` de cada mensaje, en orden
     */
    public static function messages(bool $sendsImages, array $products, string $currency, ?string $note = null): array
    {
        $products = array_slice(array_values($products), 0, self::MAX);
        $note = is_string($note) && trim($note) !== '' ? trim($note) : null;
        if ($products === []) {
            return [];
        }
        if (! $sendsImages) {
            $blocks = array_map(fn (array $p) => self::caption($p, $currency), $products);

            return [['text' => implode("\n\n", array_filter([$note, ...$blocks], fn ($b) => $b !== null && $b !== ''))]];
        }
        $out = [];
        foreach ($products as $i => $p) {
            $caption = self::caption($p, $currency);
            if ($i === 0 && $note !== null) {
                $caption = $note."\n\n".$caption;
            }
            $image = self::image($p);
            $out[] = $image !== null ? ['text' => $caption, 'media' => ['type' => 'image', 'url' => $image]] : ['text' => $caption];
        }

        return $out;
    }

    /**
     * El pie de un producto: nombre, precio, si está agotado y su enlace (una línea cada uno).
     *
     * @param  array<string, mixed>  $product
     */
    public static function caption(array $product, string $currency): string
    {
        $lines = [trim((string) ($product['name'] ?? ''))];
        $sale = (string) ($product['sale_price'] ?? '');
        $price = $sale !== '' ? $sale : (string) ($product['price'] ?? '');
        $regular = (string) ($product['regular_price'] ?? '');
        if (is_numeric($price) && (float) $price > 0) {
            $lines[] = is_numeric($regular) && (float) $regular > (float) $price
                ? __(':price (antes :regular)', ['price' => self::money($price, $currency), 'regular' => self::money($regular, $currency)])
                : self::money($price, $currency);
        }
        if (($product['stock_status'] ?? 'instock') === 'outofstock') {
            $lines[] = __('Agotado por ahora');
        }
        $url = $product['url'] ?? null;
        if (is_string($url) && preg_match('#^https?://#i', $url) === 1) {
            $lines[] = $url;
        }

        return implode("\n", array_filter($lines, fn ($l) => $l !== ''));
    }

    /**
     * La foto del producto, solo si es https (el proveedor la baja de ahí).
     *
     * @param  array<string, mixed>  $product
     */
    public static function image(array $product): ?string
    {
        $image = $product['image'] ?? null;

        return is_string($image) && str_starts_with(strtolower($image), 'https://') && mb_strlen($image) <= 2000 ? $image : null;
    }

    /**
     * Un producto del catálogo sincronizado con la forma de `product.lookup` (el agente no consulta la tienda para esto).
     *
     * @return array<string, mixed>
     */
    public static function fromCatalog(Product $p): array
    {
        return [
            'id' => (string) $p->external_id,
            'name' => (string) $p->name,
            'price' => $p->getAttribute('price'),
            'regular_price' => $p->getAttribute('regular_price'),
            'sale_price' => $p->getAttribute('sale_price'),
            'stock_status' => $p->getAttribute('stock_status'),
            'url' => $p->getAttribute('permalink'),
            'image' => $p->getAttribute('image_url'),
        ];
    }

    /** Un precio como lo escribe la bandeja: «$89.000» en pesos colombianos, «$1.250,50 MXN» en otras monedas. */
    public static function money(string $amount, string $currency): string
    {
        $decimals = in_array($currency, ['COP', 'CLP'], true) ? 0 : 2;

        return '$'.number_format((float) Decimal::of($amount), $decimals, ',', '.').($currency !== 'COP' ? ' '.$currency : '');
    }
}
