<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use App\Domain\Commerce\Models\Product;
use App\Domain\Sites\Models\Site;

/**
 * Qué producto es una página (0.95.0, docs/diseno/en-cualquier-web.md §4 y §5). Una tienda con la línea de código no dice el ID del producto que
 * la persona está mirando, pero el archivo de productos trae la dirección de cada uno: `products.page_key` guarda la huella de esa dirección y
 * aquí se busca con la de la página.
 *
 * La huella no lleva el dominio (el archivo suele traer el que da la plataforma y la persona entra por el propio: ya se busca dentro de una sola
 * web), ni lo que cambia de una visita a otra: el idioma, la colección por la que entró, la variante y las marcas de los anuncios. En una web a la
 * medida que pone el producto en la consulta (`producto.php?id=88`) esa consulta sí cuenta.
 */
final class ProductPage
{
    private const MAX = 2048;

    /** Las carpetas donde una tienda pone sus productos: lo que va antes (el idioma, la colección) no dice cuál es. */
    private const FOLDER = '#^(?:/[a-z]{2}(?:-[a-z]{2,4})?)?(?:/(?:collections|colecciones|categorias?|categories)/[^/]+)?(/(?:products?|productos?|product-page|producto-page|p|shop/p|store/p|tienda/p)/[^/]+)$#u';

    /** Lo que ponen los anuncios, los buscadores y los enlaces: nunca dice qué producto es. */
    private const NOISE = '/^(?:utm_.*|_?igr.*|gclid|gbraid|wbraid|dclid|fbclid|ttclid|li_fat_id|msclkid|srsltid|mc_[a-z]+|_ga|_gl|ref|aff|source|variant|currency|lang|locale)$/';

    /** La huella de la página, o null si no puede ser la de un producto. */
    public static function key(?string $url): ?string
    {
        if ($url === null || $url === '' || strlen($url) > self::MAX || preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['host'])) {
            return null;
        }
        $path = '/'.trim(mb_strtolower(rawurldecode($parts['path'] ?? '')), '/');
        if (! mb_check_encoding($path, 'UTF-8')) {
            return null;
        }
        if (preg_match(self::FOLDER, $path, $m) === 1) {
            return sha1($m[1]);
        }
        $query = self::query($parts['query'] ?? '');

        return $path === '/' && $query === '' ? null : sha1($path.($query !== '' ? '?'.$query : ''));
    }

    /** El producto de esa página en esa web. Si tiene variantes, el principal. */
    public static function find(Site $site, ?string $url): ?Product
    {
        $key = self::key($url);

        return $key === null ? null : Product::withoutWorkspaceScope()->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)->where('page_key', $key)
            ->whereNull('deleted_at')->orderByRaw('parent_external_id is not null')->orderBy('external_id')->first();
    }

    private static function query(string $raw): string
    {
        parse_str($raw, $all);
        $keep = array_filter($all, fn (mixed $value, int|string $name): bool => is_string($value) && $value !== '' && preg_match(self::NOISE, mb_strtolower((string) $name)) !== 1, ARRAY_FILTER_USE_BOTH);
        ksort($keep);

        return mb_strtolower(http_build_query($keep));
    }
}
