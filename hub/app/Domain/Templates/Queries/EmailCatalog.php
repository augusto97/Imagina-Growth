<?php

declare(strict_types=1);

namespace App\Domain\Templates\Queries;

use App\Domain\Recommendations\Engine\ProductCards;
use App\Domain\Sites\Models\Site;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * El catálogo de la tienda en los correos (modulos.md M08, «Carrusel de productos», 0.34.0, revisión de módulos
 * M13): **la** forma de las listas `catalogo.*` de Liquid, de la tarjeta de un producto en una plantilla (también
 * la de `recomendaciones.*`) y de lo que muestra el editor antes de enviar. Siempre del primer sitio conectado del
 * espacio de trabajo y con `workspace_id` explícito (el renderizado también corre en jobs): nunca un producto ni
 * una categoría de otro espacio de trabajo.
 *
 * - `novedades`: los productos que se pueden recomendar (`ProductCards::eligible`: publicados, con stock, sin
 *   variaciones), los más nuevos primero (el ID de WooCommerce crece con el tiempo).
 * - `en_oferta`: los que tienen un precio de oferta menor al normal, el mayor descuento primero.
 * - `categoria_<id>`: los de una categoría del sitio y sus subcategorías directas, los más vendidos primero. Una
 *   categoría que no es de este sitio (o de este espacio de trabajo) da una lista vacía.
 */
final class EmailCatalog
{
    public const LISTS = ['novedades', 'en_oferta'];

    public const CATEGORY_PREFIX = 'categoria_';

    /** Tope de cada lista (el bloque muestra hasta 8, como `recomendaciones`). */
    public const LIMIT = 8;

    /** Categorías que ofrece el editor. */
    public const MAX_CATEGORIES = 100;

    /** Productos que se leen para contar los de cada categoría. */
    private const TALLY_ROWS = 5000;

    /**
     * El sitio de la tienda: el primer sitio conectado del espacio de trabajo y su moneda.
     *
     * @return array{id: string, currency: string}|null
     */
    public static function site(string $workspaceId): ?array
    {
        $site = Site::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('created_at')->first(['id', 'currency']);
        if (! $site instanceof Site) {
            return null;
        }
        $currency = is_string($site->currency) && $site->currency !== ''
            ? $site->currency
            : (string) (DB::table('workspaces')->where('id', $workspaceId)->value('currency') ?: 'COP');

        return ['id' => (string) $site->id, 'currency' => $currency];
    }

    /** ¿Es una lista del catálogo? (`novedades`, `en_oferta` o `categoria_<id>`). */
    public static function isList(string $list): bool
    {
        return in_array($list, self::LISTS, true) || self::categoryOf($list) !== null;
    }

    /** El ID de la categoría de `categoria_<id>` (solo letras y números), o null. */
    public static function categoryOf(string $list): ?string
    {
        return preg_match('/^'.self::CATEGORY_PREFIX.'([0-9A-Za-z]{1,40})$/', $list, $m) === 1 ? $m[1] : null;
    }

    /**
     * Las tarjetas de una lista con la forma de Liquid (`nombre`, `url`, `imagen`, `precio`, `precio_normal`,
     * `en_oferta`, `calificacion`). Vacía sin tienda o si la lista no existe.
     *
     * @return list<array<string, mixed>>
     */
    public static function cards(string $workspaceId, string $list, bool $escape, int $limit = self::LIMIT): array
    {
        return array_map(fn (array $p) => self::liquidCard($p, $escape), self::products($workspaceId, $list, $limit));
    }

    /**
     * Los productos de una lista con la forma pública de `ProductCards::present`.
     *
     * @return list<array{id: string, name: string, price: string, regular_price: string|null, sale_price: string|null, currency: string, image: string|null, url: string|null, rating_avg: float|null, rating_count: int, quick_add: bool}>
     */
    public static function products(string $workspaceId, string $list, int $limit = self::LIMIT): array
    {
        $site = self::site($workspaceId);
        $query = $site === null ? null : self::query($workspaceId, $site['id'], $list);
        if ($site === null || $query === null) {
            return [];
        }
        $rows = array_values($query->limit(max(1, min($limit, self::LIMIT)))->get(ProductCards::COLUMNS)->all());

        return ProductCards::present($workspaceId, $site['id'], $rows, $site['currency']);
    }

    /**
     * Un producto (de `ProductCards::present` o del motor de recomendaciones) como lo ve una plantilla. En HTML los
     * textos se escapan; el precio es el de oferta si lo hay.
     *
     * @param  array{name: string, url: string|null, image: string|null, price: string, regular_price: string|null, sale_price: string|null, rating_avg: float|null}  $p
     * @return array<string, mixed>
     */
    public static function liquidCard(array $p, bool $escape): array
    {
        $e = fn (?string $v): string => $escape ? htmlspecialchars((string) $v, ENT_QUOTES) : (string) $v;

        return [
            'nombre' => $e($p['name']),
            'url' => $e($p['url']),
            'imagen' => $e($p['image']),
            'precio' => $p['sale_price'] ?? $p['price'],
            'precio_normal' => $p['regular_price'] ?? $p['price'],
            'en_oferta' => $p['sale_price'] !== null && $p['regular_price'] !== null && (float) $p['sale_price'] < (float) $p['regular_price'],
            'calificacion' => $p['rating_avg'],
        ];
    }

    /**
     * Lo que el editor ofrece para el carrusel: si hay tienda, cuántos productos tiene cada lista y las categorías con
     * productos (las que más tienen primero).
     *
     * @return array{available: bool, lists: array<string, int>, categories: list<array{id: string, name: string, count: int}>}
     */
    public static function overview(string $workspaceId): array
    {
        $site = self::site($workspaceId);
        if ($site === null) {
            return ['available' => false, 'lists' => array_fill_keys(self::LISTS, 0), 'categories' => []];
        }
        $lists = [];
        foreach (self::LISTS as $list) {
            $query = self::query($workspaceId, $site['id'], $list);
            $lists[$list] = $query === null ? 0 : $query->reorder()->count();
        }

        return ['available' => true, 'lists' => $lists, 'categories' => self::categories($workspaceId, $site['id'])];
    }

    /**
     * Las categorías del sitio con productos elegibles (contando las de sus subcategorías directas).
     *
     * @return list<array{id: string, name: string, count: int}>
     */
    private static function categories(string $workspaceId, string $siteId): array
    {
        $tally = [];
        foreach (ProductCards::eligible($workspaceId, $siteId)->limit(self::TALLY_ROWS)->get(['category_ids']) as $row) {
            foreach (array_unique(ProductCards::categoriesOf($row)) as $category) {
                $tally[$category] = ($tally[$category] ?? 0) + 1;
            }
        }
        if ($tally === []) {
            return [];
        }
        $rows = DB::table('product_categories')->where('workspace_id', $workspaceId)->where('site_id', $siteId)->whereNull('deleted_at')
            ->get(['external_id', 'parent_external_id', 'name']);
        $children = [];
        foreach ($rows as $row) {
            if ($row->parent_external_id !== null && (string) $row->parent_external_id !== '') {
                $children[(string) $row->parent_external_id][] = (string) $row->external_id;
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $id = (string) $row->external_id;
            $count = $tally[$id] ?? 0;
            foreach ($children[$id] ?? [] as $child) {
                $count += $tally[$child] ?? 0;
            }
            if ($count > 0 && self::categoryOf(self::CATEGORY_PREFIX.$id) !== null) {
                $out[] = ['id' => $id, 'name' => html_entity_decode((string) $row->name, ENT_QUOTES), 'count' => $count];
            }
        }
        usort($out, fn (array $a, array $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return array_slice($out, 0, self::MAX_CATEGORIES);
    }

    /** La consulta ordenada de una lista, o null si no existe o la categoría no es de este sitio. */
    private static function query(string $workspaceId, string $siteId, string $list): ?Builder
    {
        $base = ProductCards::eligible($workspaceId, $siteId);
        if ($list === 'novedades') {
            return $base->orderByRaw('CAST(external_id AS UNSIGNED) DESC')->orderByDesc('created_at');
        }
        if ($list === 'en_oferta') {
            return $base->whereNotNull('sale_price')->whereNotNull('regular_price')->where('sale_price', '>', 0)
                ->whereColumn('sale_price', '<', 'regular_price')
                ->orderByRaw('(regular_price - sale_price) / regular_price DESC')->orderByDesc('purchases_90d')->orderBy('name');
        }
        $category = self::categoryOf($list);
        if ($category === null) {
            return null;
        }
        $categories = fn () => DB::table('product_categories')->where('workspace_id', $workspaceId)->where('site_id', $siteId)->whereNull('deleted_at');
        if (! $categories()->where('external_id', $category)->exists()) {
            return null;
        }
        $children = $categories()->where('parent_external_id', $category)->orderBy('external_id')->limit(19)
            ->pluck('external_id')->map(fn ($v) => (string) $v)->all();

        return ProductCards::inCategories($base, array_values(array_unique([$category, ...$children])))
            ->orderByDesc('purchases_90d')->orderByDesc('purchases_30d')->orderBy('name');
    }
}
