<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Reader;

use Illuminate\Support\Str;

/**
 * Cómo se llama cada dato de un producto en los archivos que piden Google, Meta y TikTok (0.95.0), y en una hoja hecha a mano. En el XML los
 * nombres de Google llevan `g:` y mandan sobre los del RSS: el título para los anuncios es el que el dueño cuidó.
 */
final class FeedFields
{
    private const NAMES = [
        'id' => ['id', 'sku_id', 'item_id', 'product_id', 'offer_id', 'codigo', 'referencia'],
        'title' => ['title', 'name', 'product_name', 'item_title', 'titulo', 'nombre', 'nombre_del_producto', 'producto'],
        'description' => ['description', 'item_description', 'summary', 'content', 'descripcion'],
        'link' => ['link', 'url', 'product_url', 'product_link', 'item_url', 'enlace', 'vinculo'],
        'image' => ['image_link', 'image_url', 'image', 'main_image', 'imagen', 'foto', 'enlace_imagen', 'enlace_de_la_imagen'],
        'availability' => ['availability', 'disponibilidad'],
        'price' => ['price', 'precio', 'precio_normal'],
        'sale_price' => ['sale_price', 'precio_de_oferta', 'precio_oferta', 'precio_rebajado'],
        'sale_dates' => ['sale_price_effective_date'],
        'currency' => ['currency', 'moneda'],
        'brand' => ['brand', 'marca'],
        'gtin' => ['gtin', 'ean', 'upc', 'barcode', 'codigo_de_barras'],
        'sku' => ['mpn', 'sku'],
        'group' => ['item_group_id'],
        'category' => ['product_type', 'category', 'categoria', 'tipo_de_producto'],
        'google_category' => ['google_product_category'],
        'color' => ['color'],
        'size' => ['size', 'talla', 'tamano'],
        'material' => ['material'],
        'pattern' => ['pattern', 'estampado'],
        'gender' => ['gender', 'genero'],
        'age_group' => ['age_group'],
        'qty' => ['inventory', 'quantity', 'quantity_to_sell_on_facebook', 'cantidad'],
        'tags' => ['tags', 'etiquetas'],
        'guid' => ['guid'],
    ];

    /** Lo más largo que se guarda de un dato al leerlo: la descripción se recorta después, ya sin HTML. */
    private const MAX = ['description' => 40_000, 'link' => 2048, 'image' => 2048, 'title' => 2000];

    /** @var array<string, string>|null */
    private static ?array $byName = null;

    /** El dato al que corresponde ese nombre, o null si no lo usamos. */
    public static function of(string $name): ?string
    {
        if (self::$byName === null) {
            self::$byName = [];
            foreach (self::NAMES as $field => $names) {
                foreach ($names as $n) {
                    self::$byName[$n] = $field;
                }
            }
        }
        $key = Str::lower(Str::ascii(trim($name, " \t\n\r\"'")));
        $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', (string) preg_replace('/^(?:g|c)\s*:/', '', $key)), '_');

        return self::$byName[$key] ?? null;
    }

    public static function cut(string $field, string $value): string
    {
        $max = self::MAX[$field] ?? 1000;
        $value = trim($value);

        return strlen($value) > $max ? mb_strcut($value, 0, $max, 'UTF-8') : $value;
    }
}
