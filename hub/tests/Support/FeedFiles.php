<?php

namespace Tests\Support;

use ZipArchive;

/**
 * Archivos de productos para las pruebas (0.95.0): los mismos productos en cada formato, y los que hacen daño. Los datos son inventados.
 */
final class FeedFiles
{
    /** @var list<string> */
    private static array $paths = [];

    public static function put(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'igrfeed');
        file_put_contents($path, $content);
        self::$paths[] = $path;

        return $path;
    }

    public static function clean(): void
    {
        array_map(fn (string $p) => @unlink($p), self::$paths);
        self::$paths = [];
    }

    /** @param array<string, string> $files nombre → contenido */
    public static function zip(array $files): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'igrfeed');
        self::$paths[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    /**
     * El XML de Google, en RSS.
     *
     * @param  list<array<string, string>>  $items  campo sin `g:` → valor; `title`, `link` y `description` van sin prefijo
     */
    public static function rss(array $items, string $head = '<?xml version="1.0" encoding="UTF-8"?>'): string
    {
        $out = $head."\n".'<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel><title>Mi tienda</title><link>https://mitienda.com</link><description>Todo</description>'."\n";
        foreach ($items as $item) {
            $out .= '<item>';
            foreach ($item as $field => $value) {
                $tag = in_array($field, ['title', 'link', 'description'], true) ? $field : 'g:'.$field;
                $out .= "<{$tag}>".htmlspecialchars($value, ENT_XML1)."</{$tag}>";
            }
            $out .= "</item>\n";
        }

        return $out.'</channel></rss>';
    }

    /**
     * @param  array<string, string>  $with
     * @return array<string, string>
     */
    public static function item(string $id, string $title, string $price = '150000.00 COP', array $with = []): array
    {
        return $with + ['id' => $id, 'title' => $title, 'description' => 'Descripción de '.$title, 'link' => 'https://mitienda.com/products/p-'.$id,
            'image_link' => 'https://cdn.mitienda.com/'.$id.'.jpg', 'availability' => 'in_stock', 'price' => $price];
    }

    /**
     * El de las colecciones de Shopify.
     *
     * @param  list<array{id: string, title: string, handle: string, type?: string, vendor?: string, tags?: list<string>, html?: string, variants: list<array{title: string, price: string, currency?: string, sku?: string}>}>  $products
     */
    public static function shopify(array $products): string
    {
        $out = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<feed xml:lang="es" xmlns="http://www.w3.org/2005/Atom" xmlns:opensearch="http://a9.com/-/spec/opensearch/1.1/" xmlns:s="http://jadedpixel.com/-/spec/shopify">'
            .'<id>https://mitienda.com/collections/all.atom</id><link rel="alternate" type="text/html" href="https://mitienda.com/collections/all"/><title>Productos - Mi tienda</title><updated>2026-12-01T10:00:00-05:00</updated>';
        foreach ($products as $p) {
            $out .= '<entry><id>https://mitienda.com/products/'.$p['id'].'</id><published>2026-01-01T10:00:00-05:00</published><updated>2026-12-01T10:00:00-05:00</updated>'
                .'<link rel="alternate" type="text/html" href="https://mitienda.com/products/'.$p['handle'].'"/><title>'.htmlspecialchars($p['title'], ENT_XML1).'</title>'
                .'<s:type>'.($p['type'] ?? '').'</s:type><s:vendor>'.($p['vendor'] ?? '').'</s:vendor>'
                .'<summary type="html"><![CDATA[<table class="product"><tr><td width="200"><a href="https://mitienda.com/products/'.$p['handle'].'"><img src="https://cdn.shopify.com/s/files/1/'.$p['id'].'.jpg?v=17"></a></td>'
                .'<td><div><p><strong>Vendor: </strong>'.($p['vendor'] ?? '').'<br><strong>Type: </strong>'.($p['type'] ?? '').'<br><strong>Price: </strong>'.$p['variants'][0]['price'].'</p></div>'.($p['html'] ?? '<p>De cuero.</p>').'</td></tr></table>]]></summary>';
            foreach ($p['tags'] ?? [] as $tag) {
                $out .= "<s:tag>{$tag}</s:tag>";
            }
            foreach ($p['variants'] as $v) {
                $out .= '<s:variant><id>https://mitienda.com/products/'.$p['id'].'</id><title>'.htmlspecialchars($v['title'], ENT_XML1).'</title><s:price currency="'.($v['currency'] ?? 'COP').'">'.$v['price'].'</s:price><s:sku>'.($v['sku'] ?? '').'</s:sku><s:grams>500</s:grams></s:variant>';
            }
            $out .= '</entry>';
        }

        return $out.'</feed>';
    }
}
