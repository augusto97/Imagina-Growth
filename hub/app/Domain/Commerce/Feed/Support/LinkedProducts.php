<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Support;

use App\Domain\Commerce\Feed\Catalog\FeedLink;
use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Commerce\Support\ProductPage;
use App\Domain\Sites\Models\Site;

/**
 * Qué producto de un archivo es el de cada enlace (0.95.0, docs/diseno/en-cualquier-web.md §4), para pintar la tarjeta de lo que se mandó en un chat. El de
 * una talla es esa talla, con su precio y su foto; el de la página, el producto. Con la misma ruta en otra web, no es ninguno.
 */
final class LinkedProducts
{
    /**
     * @param  list<string>  $urls
     * @return array<string, array{product: Product, unsure: bool}> por enlace; `unsure`: su precio es de hace días (`FeedPrices`)
     */
    public static function find(string $workspaceId, array $urls): array
    {
        $keys = array_filter(array_combine($urls, array_map(ProductPage::key(...), $urls)));
        $feeds = $keys === [] ? collect() : ProductFeed::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)->where('status', ProductFeed::ACTIVE)->with('site')->get()->toBase()->keyBy('id');
        if ($feeds->isEmpty()) {
            return [];
        }
        $rows = Product::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('site_id', $feeds->pluck('site_id')->all())->whereIn('page_key', array_values(array_unique($keys)))
            ->whereIn('product_feed_id', $feeds->keys()->all())->whereNull('deleted_at')->where('status', 'publish')->orderByRaw('parent_external_id is not null')->orderBy('external_id')
            ->get(['page_key', 'permalink', 'name', 'image_url', 'price', 'regular_price', 'sale_price', 'currency', 'stock_status', 'product_feed_id', 'plus_tax'])->toBase()->groupBy('page_key');
        $found = [];
        foreach ($keys as $url => $key) {
            $here = ($rows->get($key) ?? collect())->filter(fn (Product $p): bool => self::sameWeb((string) $url, (string) $p->getAttribute('permalink'), $feeds->get((string) $p->getAttribute('product_feed_id'))?->site));
            $product = $here->first(fn (Product $p): bool => $p->getAttribute('permalink') === $url) ?? $here->first();
            if ($product !== null) {
                $found[$url] = ['product' => $product, 'unsure' => FeedAge::unsure($feeds->get((string) $product->getAttribute('product_feed_id'))?->data_at)];
            }
        }

        return $found;
    }

    private static function sameWeb(string $url, string $permalink, ?Site $site): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return strcasecmp($host, (string) parse_url($permalink, PHP_URL_HOST)) === 0 || ($site !== null && (new FeedLink($site))->owns($host));
    }
}
