<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Support;

use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Lo que una tienda con nuestro plugin contesta en vivo (`product.lookup`, docs/api-connector.md §6), con el catálogo que llegó en su archivo
 * (0.95.0, docs/diseno/en-cualquier-web.md §4). La misma forma, para que quien pregunta (el agente, la bandeja) no aprenda dos; además, la moneda de
 * cada producto, el enlace de cada talla y `as_of`, de cuándo es el dato. Lo que el archivo no dice va en null: nunca se da por disponible.
 */
final class FeedLookup
{
    private const MAX = 20;

    /** Una zapatería pasa de las veinte que manda el plugin: con menos, «¿hay en 44?» se quedaría sin su talla. */
    private const VARIATIONS = 60;

    private const COLUMNS = ['external_id', 'parent_external_id', 'type', 'name', 'sku', 'price', 'regular_price', 'sale_price', 'currency', 'stock_status', 'permalink', 'image_url', 'specs'];

    /** El archivo de donde salen los productos de esa web, o null si no es así. */
    public static function feed(?Site $site): ?ProductFeed
    {
        return $site !== null && $site->can(SiteCapabilities::PRODUCT_FEED) ? ProductFeed::activeFor($site) : null;
    }

    /** ¿Alguien contesta por un producto (sus tallas, si hay)? La tienda en vivo o, sin ella, su archivo. */
    public static function answers(Site $site): bool
    {
        return $site->can(SiteCapabilities::LIVE_STOCK) || self::feed($site) !== null;
    }

    /**
     * @param  array<string, mixed>  $args  `ids` o `search`, y `limit`
     * @return array{products: list<array<string, mixed>>, as_of: string|null}|null null si sus productos no salen de un archivo
     */
    public static function answer(Site $site, array $args): ?array
    {
        $feed = self::feed($site);
        if ($feed === null) {
            return null;
        }
        $limit = max(1, min(self::MAX, (int) ($args['limit'] ?? 10)));
        $ids = array_slice(array_values(array_unique(array_filter(array_map(fn (mixed $id): string => is_scalar($id) ? trim((string) $id) : '', (array) ($args['ids'] ?? [])), fn (string $id): bool => $id !== ''))), 0, 50);
        $rows = ($ids !== [] ? self::byCode($site, $ids) : self::byName($site, (string) ($args['search'] ?? '')))->take($limit)->values();
        $sizes = self::rows($site)->whereIn('parent_external_id', $rows->where('type', 'variable')->pluck('external_id')->all())->orderBy('id')->get(self::COLUMNS)->groupBy(fn (Product $p): string => (string) $p->getAttribute('parent_external_id'));

        return ['products' => array_values($rows->map(fn (Product $p): array => self::product($p, $sizes->get($p->external_id) ?? new Collection))->all()), 'as_of' => $feed->data_at?->toIso8601String()];
    }

    /**
     * Por su código, en el orden en que se piden. El de una talla trae el producto con todas las suyas.
     *
     * @param  list<string>  $ids
     * @return Collection<int, Product>
     */
    private static function byCode(Site $site, array $ids): Collection
    {
        $found = self::rows($site)->whereIn('external_id', $ids)->get(self::COLUMNS);
        $parents = self::rows($site)->whereIn('external_id', $found->pluck('parent_external_id')->filter()->unique()->all())->get(self::COLUMNS)->keyBy('external_id');
        $order = array_flip(array_map(mb_strtolower(...), $ids));

        return $found->sortBy(fn (Product $p): int => $order[mb_strtolower($p->external_id)] ?? count($order))
            ->map(fn (Product $p): ?Product => $p->getAttribute('parent_external_id') === null ? $p : $parents->get((string) $p->getAttribute('parent_external_id')))
            ->filter()->unique('external_id')->values()->toBase();
    }

    /** @return Collection<int, Product> los que tienen todas las palabras en el nombre, la referencia o la marca */
    private static function byName(Site $site, string $search): Collection
    {
        $words = array_slice(preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6);
        if ($words === []) {
            return new Collection;
        }
        $query = self::rows($site)->whereNull('parent_external_id');
        foreach ($words as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('brand', 'like', $like));
        }

        return $query->orderByDesc('purchases_30d')->orderBy('id')->limit(self::MAX)->get(self::COLUMNS)->toBase();
    }

    /** @return Builder<Product> lo que hoy se ofrece */
    private static function rows(Site $site): Builder
    {
        return Product::withoutWorkspaceScope()->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)->whereNull('deleted_at')->where('status', 'publish');
    }

    /**
     * @param  Collection<int, Product>  $sizes
     * @return array<string, mixed>
     */
    private static function product(Product $p, Collection $sizes): array
    {
        // Lo que hay va antes: con muchas, lo que se queda por fuera es lo agotado.
        $sizes = $sizes->sortBy(fn (Product $v): int => $v->getAttribute('stock_status') === 'outofstock' ? 1 : 0)->take(self::VARIATIONS);

        return [
            'id' => $p->external_id, 'name' => (string) $p->getAttribute('name'), 'sku' => $p->getAttribute('sku'),
            'price' => self::price($p, 'price'), 'regular_price' => self::price($p, 'regular_price'), 'sale_price' => self::price($p, 'sale_price'), 'currency' => (string) $p->getAttribute('currency'),
            'stock_status' => $p->getAttribute('stock_status'), 'stock_qty' => null, 'url' => (string) $p->getAttribute('permalink'), 'image' => $p->getAttribute('image_url'),
            'variations' => array_values($sizes->map(fn (Product $v): array => [
                'id' => $v->external_id, 'attributes' => self::options((string) $v->getAttribute('specs')), 'price' => self::price($v, 'price'), 'stock_status' => $v->getAttribute('stock_status'), 'stock_qty' => null,
                'url' => $v->getAttribute('permalink'),
            ])->all()),
        ];
    }

    /** Un precio en cero es que el archivo no lo dijo. */
    private static function price(Product $p, string $key): ?string
    {
        $value = $p->getAttribute($key);

        return is_numeric($value) && (float) $value > 0 ? (string) $value : null;
    }

    /** @return array<string, string> «Talla: 40\nColor: Negro» */
    public static function options(string $specs): array
    {
        $out = [];
        foreach (preg_split('/\n/', $specs, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            [$name, $value] = array_pad(explode(': ', $line, 2), 2, '');
            if (trim($value) !== '') {
                $out[trim($name)] = trim($value);
            }
        }

        return $out;
    }
}
