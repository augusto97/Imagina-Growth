<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Qué productos llevan «+ IVA» (0.98.0): ninguno, todos o los de unas categorías y unos productos. La regla vive en `workspaces.settings.product_tax` y
 * su resultado, en `products.plus_tax`, que es lo que lee todo lo demás. La sincronización de la tienda nunca escribe esa columna: aquí se le pone a
 * lo que llega nuevo, así que un producto que se crea mañana en una categoría marcada también lo lleva. Una variación hace lo de su producto.
 *
 * @phpstan-type Rule array{mode: 'none'|'all'|'some', categories: list<string>, items: list<string>}
 */
final class ProductTax
{
    public const MODES = ['none', 'all', 'some'];

    /** Cuántas categorías y cuántos productos sueltos se pueden elegir. */
    public const MAX = 200;

    /** @return Rule los ID son los internos de `product_categories` y `products` */
    public static function rule(Workspace $ws): array
    {
        $saved = (array) (($ws->settings ?? [])['product_tax'] ?? []);
        $ids = fn (string $key): array => array_values(array_filter((array) ($saved[$key] ?? []), 'is_string'));
        $mode = $saved['mode'] ?? 'none';

        return ['mode' => in_array($mode, self::MODES, true) ? $mode : 'none', 'categories' => $ids('categories'), 'items' => $ids('items')];
    }

    /** @param Rule $rule */
    public static function save(Workspace $ws, array $rule): void
    {
        DB::transaction(function () use ($ws, $rule): void {
            $locked = Workspace::query()->lockForUpdate()->findOrFail($ws->id); // otros módulos escriben en el mismo JSON
            $settings = (array) ($locked->settings ?? []);
            $settings['product_tax'] = $rule;
            $locked->forceFill(['settings' => $settings])->save();
            $ws->setRawAttributes($locked->getAttributes(), true);
            self::refresh($ws);
        });
    }

    /** Vuelve a poner la marca en los productos de ese negocio, o en los de uno de sus sitios. */
    public static function refresh(Workspace $ws, ?string $siteId = null): void
    {
        $rule = self::rule($ws);
        $mine = fn () => DB::table('products')->where('workspace_id', $ws->id)->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId));
        if ($rule['mode'] !== 'some') {
            $marked = $rule['mode'] === 'all';
            $mine()->where('plus_tax', ! $marked)->update(['plus_tax' => $marked]);

            return;
        }
        foreach ($mine()->distinct()->pluck('site_id') as $site) {
            [$sql, $values] = self::matches($ws->id, (string) $site, $rule);
            // Una variación no siempre trae sus categorías: hace lo de su producto.
            DB::update("UPDATE products AS p LEFT JOIN products AS m ON m.site_id = p.site_id AND m.external_id = p.parent_external_id
                SET p.plus_tax = ({$sql('p')}) OR (m.id IS NOT NULL AND ({$sql('m')})) WHERE p.workspace_id = ? AND p.site_id = ?", [...$values, ...$values, $ws->id, $site]);
        }
    }

    /** ¿Hay algo marcado? Con `none` no hace falta volver a poner nada. */
    public static function active(Workspace $ws): bool
    {
        return self::rule($ws)['mode'] !== 'none';
    }

    /**
     * Si lo lleva un producto que está llegando de la tienda.
     *
     * @param  list<string>  $categories  los códigos de sus categorías en la tienda
     */
    public static function marks(Workspace $ws, string $siteId, string $externalId, ?string $parent, array $categories): bool
    {
        $rule = self::rule($ws);
        if ($rule['mode'] !== 'some') {
            return $rule['mode'] === 'all';
        }
        if ($parent !== null && $parent !== '' && (bool) DB::table('products')->where('workspace_id', $ws->id)->where('site_id', $siteId)->where('external_id', $parent)->value('plus_tax')) {
            return true;
        }

        return in_array($externalId, self::items($ws->id, $siteId, $rule['items']), true)
            || ($categories !== [] && array_intersect($categories, self::categories($ws->id, $siteId, $rule['categories'])) !== []);
    }

    /**
     * Cuáles de esos productos lo llevan, para lo que la tienda responde en vivo, que no sabe de esta marca.
     *
     * @param  array<mixed>  $externalIds
     * @return array<string, true>
     */
    public static function among(string $workspaceId, string $siteId, array $externalIds): array
    {
        $ids = array_values(array_unique(array_map(strval(...), array_filter($externalIds, 'is_scalar'))));

        return $ids === [] ? [] : array_fill_keys(array_map(strval(...), DB::table('products')->where('workspace_id', $workspaceId)->where('site_id', $siteId)
            ->whereIn('external_id', $ids)->where('plus_tax', true)->pluck('external_id')->all()), true);
    }

    /**
     * Los productos que respondió la tienda, cada uno con `plus_tax` si lo lleva.
     *
     * @param  list<array<string, mixed>>  $products  con su `id`
     * @return list<array<string, mixed>>
     */
    public static function onto(string $workspaceId, string $siteId, array $products): array
    {
        $marked = self::among($workspaceId, $siteId, array_column($products, 'id'));

        return $marked === [] ? $products : array_map(fn (array $p): array => isset($marked[(string) ($p['id'] ?? '')]) ? $p + ['plus_tax' => true] : $p, $products);
    }

    /**
     * La condición de la regla para una fila de `products`, con su alias.
     *
     * @param  Rule  $rule
     * @return array{0: \Closure(string): string, 1: list<string>}
     */
    private static function matches(string $workspaceId, string $siteId, array $rule): array
    {
        $items = self::items($workspaceId, $siteId, $rule['items']);
        $categories = self::categories($workspaceId, $siteId, $rule['categories']);
        $sql = function (string $t) use ($items, $categories): string {
            $parts = [];
            if ($items !== []) {
                $parts[] = "{$t}.external_id IN (".implode(',', array_fill(0, count($items), '?')).')';
            }
            if ($categories !== []) {
                $parts[] = "JSON_OVERLAPS(COALESCE({$t}.category_ids, '[]'), ?)";
            }

            return $parts === [] ? '0' : implode(' OR ', $parts);
        };

        return [$sql, [...$items, ...($categories !== [] ? [json_encode($categories, JSON_THROW_ON_ERROR)] : [])]];
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> sus códigos en la tienda
     */
    private static function items(string $workspaceId, string $siteId, array $ids): array
    {
        return $ids === [] ? [] : array_values(array_map(strval(...), Product::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('site_id', $siteId)->whereIn('id', $ids)->pluck('external_id')->all()));
    }

    /**
     * Las categorías elegidas y las que están dentro de ellas.
     *
     * @param  list<string>  $ids
     * @return list<string> sus códigos en la tienda
     */
    private static function categories(string $workspaceId, string $siteId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $all = ProductCategory::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('site_id', $siteId)->get(['id', 'external_id', 'parent_external_id'])->toBase();
        $out = [];
        $next = $all->whereIn('id', $ids)->pluck('external_id')->map(strval(...))->all();
        while ($next !== []) {
            $out += array_fill_keys($next, true);
            $next = $all->filter(fn (ProductCategory $c): bool => $c->getAttribute('parent_external_id') !== null && in_array((string) $c->getAttribute('parent_external_id'), $next, true)
                && ! isset($out[(string) $c->getAttribute('external_id')]))->pluck('external_id')->map(strval(...))->all();
        }

        return array_map(strval(...), array_keys($out));
    }
}
