<?php

declare(strict_types=1);

namespace App\Domain\Recommendations\Engine;

use App\Domain\Commerce\Feed\Support\FeedPrices;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Los productos que se pueden recomendar y su tarjeta pública (api-connector.md
 * §8.3): publicados, no borrados, con stock (o bajo pedido), sin variaciones.
 * La calificación sale de las reseñas publicadas de M15 y, si el producto no
 * tiene, de la de WooCommerce. `quick_add` (0.34.0, W8): un producto simple con
 * stock se agrega al carrito desde la tarjeta; los que tienen opciones se eligen en
 * su ficha.
 *
 * Los de un archivo (0.95.0): sin precio en él no se recomiendan solos, y con un catálogo de más de tres días van sin precio (`FeedPrices`). No tienen carrito.
 */
final class ProductCards
{
    public const COLUMNS = ['external_id', 'name', 'price', 'regular_price', 'sale_price', 'currency', 'image_url', 'permalink', 'rating_avg', 'rating_count',
        'category_ids', 'purchases_7d', 'purchases_30d', 'purchases_90d', 'trend_score', 'type', 'stock_status', 'product_feed_id', 'plus_tax'];

    public static function eligible(string $workspaceId, string $siteId): Builder
    {
        return DB::table('products')
            ->where('workspace_id', $workspaceId)->where('site_id', $siteId)
            ->where('status', 'publish')->whereNull('deleted_at')->whereNull('parent_external_id')
            ->where(fn (Builder $q) => $q->whereNull('stock_status')->orWhereIn('stock_status', ['instock', 'onbackorder']))
            ->where(fn (Builder $q) => $q->whereNull('product_feed_id')->orWhere('price', '>', 0));
    }

    /**
     * Filtra por cualquiera de las categorías (el catálogo puede guardar los IDs como texto o número).
     *
     * @param  list<string>  $categories
     */
    public static function inCategories(Builder $query, array $categories): Builder
    {
        if ($categories === []) {
            return $query;
        }

        return $query->where(function (Builder $w) use ($categories): void {
            foreach (array_slice($categories, 0, 20) as $category) {
                $w->orWhereJsonContains('category_ids', $category);
                if (ctype_digit($category)) {
                    $w->orWhereJsonContains('category_ids', (int) $category);
                }
            }
        });
    }

    /**
     * @param  list<\stdClass>  $rows  filas con self::COLUMNS
     * @return list<array{id: string, name: string, price: string, regular_price: string|null, sale_price: string|null, plus_tax: bool, currency: string, image: string|null, url: string|null, rating_avg: float|null, rating_count: int, quick_add: bool}>
     */
    public static function present(string $workspaceId, string $siteId, array $rows, string $currency): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(fn (\stdClass $r) => (string) $r->external_id, $rows);
        $reviews = [];
        foreach (DB::table('reviews')->where('workspace_id', $workspaceId)->where('site_id', $siteId)->where('status', 'published')
            ->whereIn('external_product_id', $ids)->groupBy('external_product_id')
            ->selectRaw('external_product_id AS pid, AVG(rating) AS avg_rating, COUNT(*) AS n')->get() as $r) {
            $reviews[(string) $r->pid] = ['avg' => round((float) $r->avg_rating, 2), 'count' => (int) $r->n];
        }
        $unsure = FeedPrices::unsure($workspaceId, array_map(fn (\stdClass $r): mixed => $r->product_feed_id ?? null, $rows));

        return array_map(function (\stdClass $p) use ($reviews, $unsure, $currency): array {
            $id = (string) $p->external_id;
            $file = $p->product_feed_id ?? null;
            $money = function (mixed $v) use ($file, $unsure): ?string {
                $v = is_string($file) ? FeedPrices::shown($v, isset($unsure[$file])) : $v;

                return $v === null || $v === '' ? null : number_format((float) $v, 2, '.', '');
            };
            $own = $reviews[$id] ?? null;
            $wooCount = (int) ($p->rating_count ?? 0);

            return [
                'id' => $id,
                'name' => (string) $p->name,
                'price' => (string) $money($p->price),
                'regular_price' => $money($p->regular_price ?? null),
                'sale_price' => $money($p->sale_price ?? null),
                'plus_tax' => (bool) ($p->plus_tax ?? false),
                'currency' => is_string($p->currency ?? null) && $p->currency !== '' ? $p->currency : $currency,
                'image' => is_string($p->image_url ?? null) && $p->image_url !== '' ? $p->image_url : null,
                'url' => is_string($p->permalink ?? null) && $p->permalink !== '' ? $p->permalink : null,
                'rating_avg' => $own !== null ? $own['avg'] : ($wooCount > 0 && $p->rating_avg !== null ? round((float) $p->rating_avg, 2) : null),
                'rating_count' => $own !== null ? $own['count'] : $wooCount,
                'quick_add' => self::quickAdd($p),
            ];
        }, $rows);
    }

    /** ¿Se agrega al carrito desde la tarjeta? Solo los simples con stock y precio (los que tienen opciones, en su ficha) de una tienda con nuestro plugin. */
    public static function quickAdd(\stdClass $row): bool
    {
        return ($row->type ?? null) === 'simple' && ($row->product_feed_id ?? null) === null && in_array($row->stock_status ?? 'instock', [null, 'instock'], true)
            && $row->price !== null && $row->price !== '' && (float) $row->price > 0;
    }

    /**
     * Categorías de un producto como texto.
     *
     * @return list<string>
     */
    public static function categoriesOf(\stdClass $row): array
    {
        $raw = is_string($row->category_ids ?? null) ? json_decode($row->category_ids, true) : ($row->category_ids ?? []);

        return array_values(array_map('strval', array_filter((array) $raw, fn ($v) => is_string($v) || is_int($v))));
    }
}
