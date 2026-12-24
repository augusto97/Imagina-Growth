<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Catalog;

/**
 * La muestra antes de usar un archivo (0.95.0): cuántos productos trae, seis de ellos, lo que no se entendió con dos ejemplos y lo que falta por
 * preguntar. Los seis salen de todo el archivo y no solo del comienzo, y los que tienen foto y precio van primero.
 */
final class FeedLook
{
    private const SAMPLE = 6;

    /** @return array<string, mixed> */
    public static function of(FeedCatalog $catalog): array
    {
        $total = max(1, $catalog->products());
        $picked = $options = [];
        $n = 0;
        foreach ($catalog->rows() as $row) {
            if ($row['parent_external_id'] !== null) {
                $options[$row['parent_external_id']] = ($options[$row['parent_external_id']] ?? 0) + 1;

                continue;
            }
            $place = min(self::SAMPLE - 1, intdiv($n++ * self::SAMPLE, $total));
            $good = ($row['image_url'] !== null ? 2 : 0) + ((float) $row['price'] > 0 ? 1 : 0);
            if (! isset($picked[$place]) || $good > $picked[$place]['good']) {
                $picked[$place] = ['good' => $good, 'product' => self::product($row, $options[(string) $row['external_id']] ?? 0)];
            }
            $options = [];
        }

        return [
            'products' => $catalog->products(),
            'sample' => array_values(array_map(fn (array $p): array => $p['product'], $picked)),
            'notes' => array_map(fn (string $key, array $note): array => ['key' => $key] + $note, array_keys($catalog->notes()), $catalog->notes()),
            'currencies' => $catalog->currencies(),
            'question' => $catalog->question(),
            'other_host' => $catalog->otherHost(),
        ];
    }

    /**
     * @param  array<string, string|null>  $row
     * @return array<string, mixed>
     */
    public static function product(array $row, int $options): array
    {
        return [
            'name' => $row['name'], 'image' => $row['image_url'], 'url' => $row['permalink'],
            'price' => (float) $row['price'] > 0 ? $row['price'] : null, 'regular_price' => $row['sale_price'] !== null ? $row['regular_price'] : null, 'currency' => $row['currency'],
            'stock' => $row['stock_status'], 'options' => $options,
        ];
    }
}
