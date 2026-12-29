<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use App\Domain\Commerce\Feed\Support\FeedAge;
use App\Domain\Commerce\Feed\Support\FeedPrices;
use App\Domain\Commerce\Models\ProductFeed;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Los productos que el equipo elige para mandar en un chat, con el catálogo del hub: el precio y si hay se consultan al enviar.
 *
 * Los de un archivo (0.95.0) no van a un carrito ni a un enlace de pago de la tienda (`cart`), y dicen de cuándo es el catálogo: `catalog.at` y, si pasa
 * de tres días, `stale`. Ahí el mensaje sale con el enlace y sin precio, y la lista tampoco lo muestra. `cart` de afuera es falso solo si ninguno puede.
 */
final class ProductPicker
{
    private const LIMIT = 12;

    /** @return array{data: list<array<string, mixed>>, cart: bool, catalog: array{at: string|null, stale: bool}|null} */
    public static function search(string $workspaceId, string $q): array
    {
        $rows = self::published($workspaceId)->whereIn('type', ['simple', 'variable'])
            ->when($q !== '', fn (Builder $w) => $w->where(fn (Builder $x) => $x->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%')->orWhere('sku', $q)))
            ->orderByDesc('purchases_30d')->limit(self::LIMIT)->get(['external_id', 'type', 'name', 'sku', 'price', 'currency', 'stock_status', 'image_url', 'permalink', 'product_feed_id', 'plus_tax']);
        $feeds = ProductFeed::query()->where('workspace_id', $workspaceId)->where('status', ProductFeed::ACTIVE)->get(['id', 'data_at'])->toBase();
        $shown = $feeds->whereIn('id', $rows->pluck('product_feed_id')->filter()->all());
        $unsure = $shown->filter(fn (ProductFeed $f): bool => FeedAge::unsure($f->data_at))->keyBy('id');

        return [
            'data' => array_values($rows->map(function (\stdClass $r) use ($unsure): array {
                $file = is_string($r->product_feed_id) ? $r->product_feed_id : null;

                return ['id' => (string) $r->external_id, 'name' => (string) $r->name, 'sku' => $r->sku, 'price' => $file === null ? $r->price : FeedPrices::shown($r->price, $unsure->has($file)),
                    'plus_tax' => (bool) $r->plus_tax, 'currency' => $r->currency, 'in_stock' => $r->stock_status !== 'outofstock', 'image' => $r->image_url, 'url' => $r->permalink, 'variable' => $r->type === 'variable', 'cart' => $file === null];
            })->all()),
            'cart' => $feeds->isEmpty() || self::published($workspaceId)->whereNull('product_feed_id')->exists(),
            'catalog' => $shown->isEmpty() ? null : [
                'at' => $shown->contains(fn (ProductFeed $f): bool => $f->data_at === null) ? null : $shown->min(fn (ProductFeed $f): string => (string) $f->data_at?->toIso8601String()),
                'stale' => $unsure->isNotEmpty(),
            ],
        ];
    }

    private static function published(string $workspaceId): Builder
    {
        return DB::table('products')->where('workspace_id', $workspaceId)->whereNull('deleted_at')->where('status', 'publish');
    }
}
