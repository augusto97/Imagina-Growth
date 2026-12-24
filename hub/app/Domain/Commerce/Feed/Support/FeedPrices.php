<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Support;

use App\Domain\Commerce\Models\ProductFeed;
use Carbon\CarbonImmutable;

/**
 * Qué se puede mostrar de un producto que salió de un archivo sin que nadie lo confirme antes (0.95.0, docs/diseno/en-cualquier-web.md §5): la ficha que
 * manda el equipo, las tarjetas del chat, los comentarios, los correos y el quiz. El precio que el archivo no trae no es cero, y con un catálogo de más de
 * tres días no va ni el precio ni si hay: el de hoy se ve en el enlace. Los productos que manda el plugin no cambian en nada.
 */
final class FeedPrices
{
    /** Lo que se le quita a un producto cuando su dato es de hace días. */
    public const UNSURE = ['price' => null, 'regular_price' => null, 'sale_price' => null, 'stock_status' => null];

    /**
     * Los productos que contestó `product.lookup`, para mandárselos a alguien. Solo la respuesta de un archivo dice de cuándo es (`as_of`).
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public static function toSend(array $data): array
    {
        $products = array_values(array_filter((array) ($data['products'] ?? []), is_array(...)));
        $unsure = array_key_exists('as_of', $data) && FeedAge::unsure(is_string($data['as_of']) ? CarbonImmutable::parse($data['as_of']) : null);

        return $unsure ? array_map(fn (array $p): array => self::UNSURE + $p, $products) : $products;
    }

    /** El precio que se muestra: ninguno si el archivo no lo trae o si es de hace días. */
    public static function shown(mixed $price, bool $unsure): ?string
    {
        return ! $unsure && is_numeric($price) && (float) $price > 0 ? (string) $price : null;
    }

    /**
     * De esos archivos, los que ya no dan un precio seguro.
     *
     * @param  iterable<mixed>  $feeds  el `product_feed_id` de cada producto: los que mandó el plugin no traen
     * @return array<string, true>
     */
    public static function unsure(string $workspaceId, iterable $feeds): array
    {
        $ids = [];
        foreach ($feeds as $id) {
            is_string($id) && $id !== '' ? $ids[$id] = true : null;
        }
        $found = $ids === [] ? [] : ProductFeed::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)->whereIn('id', array_keys($ids))->get(['id', 'data_at'])->all();

        return array_fill_keys(array_map(fn (ProductFeed $f): string => $f->id, array_filter($found, fn (ProductFeed $f): bool => FeedAge::unsure($f->data_at))), true);
    }
}
