<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Update;

use App\Domain\Commerce\Feed\Catalog\FeedCatalog;
use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Commerce\Support\ProductTax;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Compara el catálogo que llegó con el que está en uso y lo cambia de una vez (0.95.0): primero se prepara aparte, sin tocar nada, y se guarda en una
 * sola transacción, así nadie ve medio catálogo. Solo se escriben las filas cuya huella cambió. Un producto que ya no viene queda quitado, no
 * borrado: lo que se conversó o se cotizó no cambia y, si vuelve, es el mismo.
 */
final class SaveFeedProducts
{
    private const CHUNK = 500;

    /** Un precio que se mueve más que esto cambió de golpe. */
    private const JUMP = 0.6;

    /** @param  string  $feedId  el archivo que queda en uso: sus productos son los que se comparan */
    public function prepare(string $feedId, Site $site, FeedCatalog $catalog): FeedChanges
    {
        $now = $this->current($site);
        $before = count(array_filter($now, fn (array $row): bool => $row['live'] && $row['feed'] === $feedId && $row['top']));
        $path = tempnam(sys_get_temp_dir(), 'productos');
        $out = $path === false ? false : fopen($path, 'wb');
        if ($path === false || $out === false) {
            throw new RuntimeException('Sin espacio para preparar los productos.');
        }
        $seen = $new = $back = $prices = $soldOut = $inStock = $other = [];
        $compared = $jumped = 0;
        $examples = [];
        foreach ($catalog->rows() as $row) {
            $key = FeedCatalog::fold((string) $row['external_id']);
            $code = (string) ($row['parent_external_id'] ?? $row['external_id']);
            $top = $row['parent_external_id'] === null;
            $seen[$key] = true;
            $was = $now[$key] ?? null;
            $live = $was !== null && $was['live'];
            if ($live && $top && (float) $was['price'] > 0 && (float) $row['price'] > 0) {
                $compared++;
                if ($was['currency'] !== $row['currency'] || abs((float) $row['price'] - (float) $was['price']) / (float) $was['price'] > self::JUMP) {
                    $jumped++;
                    if (count($examples) < 3) {
                        $examples[] = ['name' => mb_substr((string) $row['name'], 0, 120), 'from' => $was['price'], 'from_currency' => $was['currency'], 'to' => (string) $row['price'], 'to_currency' => (string) $row['currency']];
                    }
                }
            }
            if ($live && $was['hash'] === $row['content_hash'] && $was['feed'] === $feedId) {
                continue;
            }
            fwrite($out, json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
            if (! $live) {
                $top ? ($was === null ? $new[$code] = true : $back[$code] = true) : $other[$code] = true;

                continue;
            }
            if ($was['hash'] === $row['content_hash']) {
                continue; // lo mismo, que ahora sale de este archivo
            }
            $price = ! self::same($was['price'], (string) $row['price']) || $was['currency'] !== ($row['currency'] ?? $was['currency']);
            $stock = $top && $was['stock'] !== $row['stock_status'];
            if ($price) {
                $prices[$code] = true;
            }
            if ($stock && $row['stock_status'] === 'outofstock') {
                $soldOut[$code] = true;
            } elseif ($stock && $was['stock'] === 'outofstock') {
                $inStock[$code] = true;
            } elseif (! $price) {
                $other[$code] = true;
            }
        }
        fclose($out);
        $gone = array_filter(array_diff_key($now, $seen), fn (array $row): bool => $row['live']);

        return new FeedChanges($path, array_column($gone, 'id'), [
            'prices' => count(array_diff_key($prices, $new, $back)), 'new' => count($new), 'back' => count($back), 'sold_out' => count($soldOut), 'in_stock' => count($inStock),
            'other' => count(array_diff_key($other, $new, $back, $prices, $soldOut, $inStock)), 'removed' => count(array_filter($gone, fn (array $row): bool => $row['top'])),
        ], ['compared' => $compared, 'jumped' => $jumped, 'examples' => $examples], $catalog->categories(), $before, $catalog->products());
    }

    /**
     * Lo guarda de una vez, con lo que cambia en el archivo (`$then`) en la misma transacción.
     *
     * @param  ProductFeed  $from  de cuál se leyó: el mismo, o el borrador que lo reemplaza
     * @param  callable(): void  $then
     *
     * @throws FeedGone si alguien lo quitó mientras se leía
     */
    public function save(FeedChanges $changes, ProductFeed $feed, ProductFeed $from, Site $site, string $currency, callable $then): void
    {
        DB::transaction(function () use ($changes, $feed, $from, $site, $currency, $then): void {
            DB::table('sites')->where('id', $site->id)->lockForUpdate()->value('id');
            FeedGone::check($from);
            $at = now();
            $in = fopen($changes->path, 'rb') ?: throw new RuntimeException('Se perdió lo que se había preparado.');
            $rows = [];
            while (($line = fgets($in)) !== false) {
                /** @var array<string, string|null> $row */
                $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $rows[] = ['currency' => $row['currency'] ?? $currency] + $row + [
                    'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'product_feed_id' => $feed->id,
                    'slug' => null, 'short_description' => null, 'source_updated_at' => null, 'deleted_at' => null, 'created_at' => $at, 'updated_at' => $at,
                ];
                if (count($rows) === self::CHUNK) {
                    $this->write($rows);
                    $rows = [];
                }
            }
            fclose($in);
            $this->write($rows);
            foreach (array_chunk($changes->gone, 1000) as $ids) {
                DB::table('products')->whereIn('id', $ids)->update(['status' => 'deleted', 'deleted_at' => $at, 'updated_at' => $at]);
            }
            $this->categories($changes->categories, $site);
            // El archivo no sabe cuáles llevan «+ IVA» (0.98.0): lo dice la regla del negocio, también para los nuevos.
            if (ProductTax::active($workspace = Workspace::query()->findOrFail($site->workspace_id))) {
                ProductTax::refresh($workspace, $site->id);
            }
            $then();
        });
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function write(array $rows): void
    {
        if ($rows !== []) {
            // Los que ya estaban conservan su `id`, sus ventas y su fecha: solo cambia lo que dice el archivo.
            DB::table('products')->upsert($rows, ['site_id', 'external_id'], array_values(array_diff(array_keys($rows[0]), ['id', 'site_id', 'created_at'])));
        }
    }

    /**
     * Las categorías del archivo llevan un código propio, una «c» y su huella (solo letras y números, para que sirva en `catalogo.categoria_<id>` de los
     * correos): las que dejó de usar quedan quitadas.
     *
     * @param  array<string, array{name: string, parent: string|null}>  $categories
     */
    private function categories(array $categories, Site $site): void
    {
        $have = ProductCategory::withoutWorkspaceScope()->where('site_id', $site->id)->whereNull('deleted_at')->pluck('content_hash', 'external_id')->all();
        $at = now();
        $rows = [];
        foreach ($categories as $id => $category) {
            $hash = substr(hash('sha256', json_encode([$category['name'], null, $category['parent']], JSON_THROW_ON_ERROR)), 0, 32);
            if (($have[$id] ?? null) !== $hash) {
                $rows[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'external_id' => $id, 'parent_external_id' => $category['parent'],
                    'name' => $category['name'], 'slug' => null, 'content_hash' => $hash, 'deleted_at' => null, 'created_at' => $at, 'updated_at' => $at];
            }
        }
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table('product_categories')->upsert($chunk, ['site_id', 'external_id'], ['name', 'parent_external_id', 'content_hash', 'deleted_at', 'updated_at']);
        }
        foreach (array_chunk(array_keys(array_diff_key($have, $categories)), 1000) as $gone) {
            DB::table('product_categories')->where('site_id', $site->id)->whereIn('external_id', $gone)->update(['deleted_at' => $at, 'updated_at' => $at]);
        }
    }

    /** @return array<string, array{id: string, hash: string, price: string, currency: string, stock: string|null, feed: string|null, live: bool, top: bool}> por código */
    private function current(Site $site): array
    {
        $out = [];
        foreach (DB::table('products')->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)->select(['id', 'external_id', 'parent_external_id', 'content_hash', 'price', 'currency', 'stock_status', 'product_feed_id', 'deleted_at'])->cursor() as $row) {
            $out[FeedCatalog::fold((string) $row->external_id)] = ['id' => $row->id, 'hash' => (string) $row->content_hash, 'price' => (string) $row->price, 'currency' => (string) $row->currency, 'stock' => $row->stock_status, 'feed' => $row->product_feed_id, 'live' => $row->deleted_at === null, 'top' => $row->parent_external_id === null];
        }

        return $out;
    }

    private static function same(string $a, string $b): bool
    {
        return round((float) $a * 100) === round((float) $b * 100);
    }
}
