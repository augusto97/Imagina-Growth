<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Projectors;

use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Commerce\Support\ProductTax;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;

/**
 * Proyección de catalog.* en products y product_categories. Aplica solo
 * eventos más nuevos que el último aplicado (source_updated_at).
 */
final class CatalogProjector
{
    /**
     * @param  array<string, mixed>  $envelope
     */
    public function project(Workspace $workspace, Site $site, array $envelope): void
    {
        $p = $envelope['properties'] ?? [];
        $at = CarbonImmutable::parse((string) $envelope['occurred_at'])->utc();

        match ($envelope['event']) {
            'catalog.product_upserted' => $this->upsertProduct($workspace, $site, $p, $at),
            'catalog.product_deleted' => $this->touchProduct($site, (string) $p['product_id'], $at, ['deleted_at' => $at, 'status' => 'deleted']),
            'catalog.stock_changed' => $this->touchProduct($site, (string) $p['product_id'], $at, array_filter([
                'stock_status' => (string) $p['to_status'],
                'stock_qty' => isset($p['qty']) ? Decimal::of((string) $p['qty']) : null,
            ], fn ($v) => $v !== null)),
            'catalog.price_changed' => $this->touchProduct($site, (string) $p['product_id'], $at, ['price' => Decimal::of((string) $p['to'])]),
            'catalog.category_upserted' => $this->upsertCategory($workspace, $site, $p),
            'catalog.category_deleted' => ProductCategory::query()->where('site_id', $site->id)->where('external_id', (string) $p['category_id'])->update(['deleted_at' => $at]),
            default => null,
        };
    }

    /** @param array<string, mixed> $p */
    private function upsertProduct(Workspace $workspace, Site $site, array $p, CarbonImmutable $at): void
    {
        /** @var Product|null $product */
        $product = Product::query()->where('site_id', $site->id)->where('external_id', (string) $p['product_id'])->first();
        if ($product !== null && $product->source_updated_at !== null && $product->source_updated_at->gt($at)) {
            return;
        }
        $money = fn ($v) => $v === null ? null : Decimal::of((string) $v);
        $attributes = [
            'workspace_id' => $workspace->id,
            'site_id' => $site->id,
            'external_id' => (string) $p['product_id'],
            'parent_external_id' => isset($p['parent_id']) ? (string) $p['parent_id'] : null,
            'type' => (string) $p['type'],
            'sku' => $p['sku'] ?? null,
            'name' => mb_substr((string) $p['name'], 0, 300),
            'slug' => $p['slug'] ?? null,
            'permalink' => $p['permalink'] ?? null,
            'image_url' => $p['image_url'] ?? null,
            'category_ids' => array_values(array_map('strval', (array) ($p['category_ids'] ?? []))),
            'brand' => $p['brand'] ?? null,
            'price' => Decimal::of((string) $p['price']),
            'regular_price' => $money($p['regular_price'] ?? null),
            'sale_price' => $money($p['sale_price'] ?? null),
            'currency' => $p['currency'] ?? $site->currency ?? $workspace->currency,
            'stock_status' => (string) $p['stock_status'],
            'stock_qty' => isset($p['stock_qty']) ? Decimal::of((string) $p['stock_qty']) : null,
            'rating_avg' => $p['rating_avg'] ?? null,
            'rating_count' => $p['rating_count'] ?? null,
            'cost' => $money($p['cost'] ?? null),
            'status' => (string) $p['status'],
            'content_hash' => (string) $p['hash'],
            'source_updated_at' => $at,
            'deleted_at' => null,
        ];
        // v15: el GTIN solo cambia si el evento lo trae (un plugin anterior a la 0.1.19 no lo envía y no lo borra).
        if (array_key_exists('gtin', $p)) {
            $attributes['gtin'] = self::gtin($p['gtin']);
        }
        // v22: lo mismo con la descripción, los atributos y las etiquetas (0.80.0); vacíos se guardan como null.
        foreach (['short_description' => 600, 'description' => 1500] as $field => $max) {
            if (array_key_exists($field, $p)) {
                $attributes[$field] = trim(mb_substr((string) ($p[$field] ?? ''), 0, $max)) ?: null;
            }
        }
        if (array_key_exists('attributes', $p)) {
            $attributes['specs'] = self::specs($p['attributes']);
        }
        if (array_key_exists('tags', $p)) {
            $attributes['tags'] = implode(', ', array_filter(array_map('strval', array_filter((array) $p['tags'], 'is_scalar')))) ?: null;
        }
        // La tienda no sabe si lleva «+ IVA» (0.98.0): lo dice la regla del negocio, también para los nuevos.
        $attributes['plus_tax'] = ProductTax::marks($workspace, $site->id, $attributes['external_id'], $attributes['parent_external_id'], $attributes['category_ids']);
        $moved = $attributes['parent_external_id'] === null && ($product === null ? $attributes['plus_tax'] : $product->plus_tax !== $attributes['plus_tax']);
        if ($product === null) {
            Product::query()->create($attributes);
        } else {
            $product->forceFill($attributes)->save();
        }
        // Una talla o un color hace lo de su producto, y la tienda puede mandar solo el producto (al moverlo de categoría).
        if ($moved) {
            Product::query()->where('site_id', $site->id)->where('parent_external_id', $attributes['external_id'])->update(['plus_tax' => $attributes['plus_tax']]);
        }
    }

    /** Los atributos de la ficha en una línea cada uno: «Material: Lana, Algodón». */
    private static function specs(mixed $attributes): ?string
    {
        $lines = [];
        foreach ((array) $attributes as $attribute) {
            $attribute = (array) $attribute; // el evento puede traerlos como objetos
            $values = implode(', ', array_map('strval', array_filter((array) ($attribute['values'] ?? []), 'is_scalar')));
            if (trim((string) ($attribute['name'] ?? '')) !== '' && $values !== '') {
                $lines[] = trim((string) $attribute['name']).': '.$values;
            }
        }

        return $lines === [] ? null : mb_substr(implode("\n", $lines), 0, 8000);
    }

    /** El GTIN, EAN o UPC solo con dígitos (8 a 14), como lo valida el esquema; cualquier otra cosa es null. */
    public static function gtin(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('/^[0-9]{8,14}$/', $value) === 1 ? $value : null;
    }

    /** @param array<string, mixed> $changes */
    private function touchProduct(Site $site, string $externalId, CarbonImmutable $at, array $changes): void
    {
        $product = Product::query()->where('site_id', $site->id)->where('external_id', $externalId)->first();
        if ($product === null || ($product->source_updated_at !== null && $product->source_updated_at->gt($at))) {
            return;
        }
        $product->forceFill($changes + ['source_updated_at' => $at])->save();
    }

    /** @param array<string, mixed> $p */
    private function upsertCategory(Workspace $workspace, Site $site, array $p): void
    {
        $category = ProductCategory::query()->updateOrCreate(
            ['site_id' => $site->id, 'external_id' => (string) $p['category_id']],
            [
                'workspace_id' => $workspace->id,
                'parent_external_id' => isset($p['parent_id']) ? (string) $p['parent_id'] : null,
                'name' => mb_substr((string) $p['name'], 0, 200),
                'slug' => $p['slug'] ?? null,
                // El hash lo calcula el origen (como en los productos): así la conciliación nocturna compara lo mismo.
                'content_hash' => isset($p['hash']) && is_string($p['hash']) ? $p['hash'] : substr(hash('sha256', json_encode([$p['name'], $p['slug'] ?? null, $p['parent_id'] ?? null]) ?: ''), 0, 32),
                'deleted_at' => null,
            ],
        );
        // Quedó dentro de otra: puede llevar «+ IVA» por ella (0.98.0).
        if (($category->wasRecentlyCreated || $category->wasChanged('parent_external_id')) && $category->getAttribute('parent_external_id') !== null && ProductTax::rule($workspace)['categories'] !== []) {
            ProductTax::refresh($workspace, $site->id);
        }
    }
}
