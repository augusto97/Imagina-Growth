<?php

use App\Domain\Commerce\Feed\FeedProblem;
use App\Domain\Commerce\Feed\Reader\FeedItems;
use App\Domain\Commerce\Feed\Reader\PlainFile;
use Tests\Support\FeedFiles;

/*
 * Leer el archivo de productos de una tienda (0.95.0, docs/diseno/en-cualquier-web.md §4): cada formato, comprimido o no, en cualquier codificación
 * razonable, y los archivos hechos para hacer daño.
 */

/** @return array{format: string, items: list<array<string, mixed>>} */
function readFeedFile(string $path, int $max = 104_857_600, int $most = 50_000): array
{
    $plain = FeedFiles::put('');
    PlainFile::write($path, $plain, $max);
    $feed = FeedItems::open($plain, $most);

    return ['format' => $feed->format, 'items' => iterator_to_array($feed->each(), false)];
}

function feedProblemOf(Closure $read): ?FeedProblem
{
    try {
        $read();
    } catch (FeedProblem $e) {
        return $e;
    }

    return null;
}

afterEach(fn () => FeedFiles::clean());

it('lee el XML de Google en RSS, con sus campos y sin confundirlos con los de adentro', function () {
    $xml = <<<'XML'
    <?xml version="1.0"?>
    <rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">
    <channel><title>Mi tienda</title><link>https://mitienda.com</link><description>x</description>
    <item>
      <title>Nombre corto</title><g:title>Tenis negros &amp; blancos</g:title><link>https://mitienda.com/products/tenis?a=1&amp;b=2</link>
      <description><![CDATA[<p>Cuero <b>real</b></p>]]></description>
      <g:id>SKU-1</g:id><g:image_link>https://cdn.mitienda.com/1.jpg</g:image_link><g:additional_image_link>https://cdn.mitienda.com/2.jpg</g:additional_image_link>
      <g:price>150000.00 COP</g:price><g:sale_price>120000.00 COP</g:sale_price><g:sale_price_effective_date>2026-12-01T00:00-0500/2026-12-31T23:59-0500</g:sale_price_effective_date>
      <g:availability>in_stock</g:availability><g:brand>Marca</g:brand><g:gtin>7701234567890</g:gtin><g:item_group_id>TENIS</g:item_group_id><g:size>40</g:size><g:color>Negro</g:color>
      <g:product_type>Calzado &gt; Tenis</g:product_type>
      <g:shipping><g:country>CO</g:country><g:price>9900.00 COP</g:price></g:shipping>
    </item>
    <item><g:id>SKU-2</g:id><title>Gorra</title><link>https://mitienda.com/products/gorra</link><g:price>50000.00 COP</g:price></item>
    </channel></rss>
    XML;
    ['format' => $format, 'items' => $items] = readFeedFile(FeedFiles::put($xml));

    expect($format)->toBe('google_xml')->and($items)->toHaveCount(2)
        ->and($items[0])->toMatchArray(['id' => 'SKU-1', 'title' => 'Tenis negros & blancos', 'link' => 'https://mitienda.com/products/tenis?a=1&b=2', 'image' => 'https://cdn.mitienda.com/1.jpg',
            'price' => '150000.00 COP', 'sale_price' => '120000.00 COP', 'availability' => 'in_stock', 'brand' => 'Marca', 'gtin' => '7701234567890', 'group' => 'TENIS', 'size' => '40', 'color' => 'Negro', 'category' => 'Calzado > Tenis'])
        ->and($items[0]['description'])->toBe('<p>Cuero <b>real</b></p>')
        ->and($items[1])->not->toHaveKey('sale_price')->and($items[1]['price'])->toBe('50000.00 COP');
});

it('lee el XML de Google en Atom, donde el enlace va en un atributo', function () {
    $xml = '<?xml version="1.0" encoding="utf-8"?><feed xmlns="http://www.w3.org/2005/Atom" xmlns:g="http://base.google.com/ns/1.0"><title>Mi tienda</title><link href="https://mitienda.com" rel="alternate"/>'
        .'<entry><id>urn:1</id><g:id>A-1</g:id><title>Bolso</title><link href="https://mitienda.com/p/bolso"/><summary>De cuero</summary><g:price>99.90 USD</g:price><g:availability>out of stock</g:availability></entry></feed>';
    ['format' => $format, 'items' => $items] = readFeedFile(FeedFiles::put($xml));

    expect($format)->toBe('google_xml')->and($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['id' => 'A-1', 'title' => 'Bolso', 'link' => 'https://mitienda.com/p/bolso', 'description' => 'De cuero', 'price' => '99.90 USD', 'availability' => 'out of stock']);
});

it('lee el de las colecciones de Shopify: un producto por entrada, con sus variantes', function () {
    ['format' => $format, 'items' => $items] = readFeedFile(FeedFiles::put(FeedFiles::shopify([
        ['id' => '632', 'title' => 'Tenis urbanos', 'handle' => 'tenis-urbanos', 'type' => 'Calzado', 'vendor' => 'Marca', 'tags' => ['negro', 'hombre'], 'html' => '<p>Suela de goma.</p>',
            'variants' => [['title' => '40 / Negro', 'price' => '150000.00', 'sku' => 'T-40'], ['title' => '41 / Negro', 'price' => '155000.00', 'sku' => 'T-41']]],
        ['id' => '633', 'title' => 'Gorra', 'handle' => 'gorra', 'variants' => [['title' => 'Default Title', 'price' => '50000.00']]],
    ])));

    expect($format)->toBe('shopify')->and($items)->toHaveCount(3)
        ->and($items[0])->toMatchArray(['group' => '632', 'title' => 'Tenis urbanos', 'variant' => '40 / Negro', 'price' => '150000.00', 'currency' => 'COP', 'sku' => 'T-40', 'brand' => 'Marca', 'category' => 'Calzado', 'tags' => 'negro, hombre',
            'link' => 'https://mitienda.com/products/tenis-urbanos', 'image' => 'https://cdn.shopify.com/s/files/1/632.jpg?v=17', 'description' => '<p>Suela de goma.</p></td></tr></table>'])
        ->and($items[0]['id'])->not->toBe($items[1]['id'])
        ->and($items[2])->toMatchArray(['id' => '633', 'title' => 'Gorra'])->and($items[2])->not->toHaveKey('group')->and($items[2])->not->toHaveKey('variant');
});

it('lee el texto con tabuladores, con comillas sueltas y con un valor en varios renglones', function () {
    $tsv = "id\ttitle\tdescription\tlink\timage link\tavailability\tprice\tbrand\n"
        ."1\tPantalla 14\" azul\t\"Una \"\"buena\"\" pantalla\nde dos renglones\"\thttps://mitienda.com/p/1\thttps://cdn.mitienda.com/1.jpg\tin stock\t15.00 USD\tMarca\n"
        ."2\t\"Vintage\" camiseta\tAlgodón\thttps://mitienda.com/p/2\thttps://cdn.mitienda.com/2.jpg\tout of stock\t20.00 USD\tMarca\n";
    ['format' => $format, 'items' => $items] = readFeedFile(FeedFiles::put($tsv));

    expect($format)->toBe('google_text')->and($items)->toHaveCount(2)
        ->and($items[0])->toMatchArray(['id' => '1', 'title' => 'Pantalla 14" azul', 'description' => "Una \"buena\" pantalla\nde dos renglones", 'image' => 'https://cdn.mitienda.com/1.jpg', 'price' => '15.00 USD'])
        ->and($items[1])->toMatchArray(['id' => '2', 'title' => '"Vintage" camiseta', 'description' => 'Algodón', 'availability' => 'out of stock']);
});

it('lee el CSV con coma o punto y coma, y los nombres que usan otras plataformas', function () {
    $comma = "\xEF\xBB\xBFsku_id,title,description,link,image_link,availability,price\r\n77,\"Bolso, grande\",\"De cuero\",https://mitienda.com/p/77,https://cdn.mitienda.com/77.jpg,in stock,99.90 USD\r\n";
    $semi = "g:id;g:title;g:price;Product Type\n8;Gorra;50000 COP;Ropa > Gorras\n";

    expect(readFeedFile(FeedFiles::put($comma))['items'][0])->toMatchArray(['id' => '77', 'title' => 'Bolso, grande', 'price' => '99.90 USD'])
        ->and(readFeedFile(FeedFiles::put($semi))['items'][0])->toMatchArray(['id' => '8', 'title' => 'Gorra', 'price' => '50000 COP', 'category' => 'Ropa > Gorras']);
});

it('abre el archivo comprimido y lo reconoce por lo que trae, no por su nombre', function () {
    $rss = FeedFiles::rss([FeedFiles::item('1', 'Tenis')]);

    expect(readFeedFile(FeedFiles::put((string) gzencode($rss)))['items'])->toHaveCount(1)
        ->and(readFeedFile(FeedFiles::put(gzencode(substr($rss, 0, 200)).gzencode(substr($rss, 200))))['items'])->toHaveCount(1)
        ->and(readFeedFile(FeedFiles::zip(['__MACOSX/._productos.xml' => 'x', 'leeme.pdf' => '%PDF', 'productos.xml' => $rss]))['items'])->toHaveCount(1)
        ->and(readFeedFile(FeedFiles::zip(['productos' => $rss]))['items'])->toHaveCount(1);
});

it('entiende la codificación que traiga', function () {
    $tsv = "id\ttitle\tprice\n1\tPiña añeja\t15.00 USD\n2\tCafé\t9.00 USD\n";
    $latin = mb_convert_encoding($tsv, 'Windows-1252', 'UTF-8');
    $xml = '<rss xmlns:g="http://base.google.com/ns/1.0"><channel><item><g:id>1</g:id><title>Piña añeja</title><g:price>15.00 USD</g:price></item></channel></rss>';

    expect(array_column(readFeedFile(FeedFiles::put($latin))['items'], 'title'))->toBe(['Piña añeja', 'Café'])
        ->and(array_column(readFeedFile(FeedFiles::put("\xFF\xFE".mb_convert_encoding($tsv, 'UTF-16LE', 'UTF-8')))['items'], 'title'))->toBe(['Piña añeja', 'Café'])
        // Sin decir cuál es, diciendo una y trayendo otra, y diciéndola bien.
        ->and(readFeedFile(FeedFiles::put(mb_convert_encoding($xml, 'Windows-1252', 'UTF-8')))['items'][0]['title'])->toBe('Piña añeja')
        ->and(readFeedFile(FeedFiles::put('<?xml version="1.0" encoding="UTF-8"?>'.mb_convert_encoding($xml, 'Windows-1252', 'UTF-8')))['items'][0]['title'])->toBe('Piña añeja')
        ->and(readFeedFile(FeedFiles::put('<?xml version="1.0" encoding="ISO-8859-1"?>'.mb_convert_encoding($xml, 'Windows-1252', 'UTF-8')))['items'][0]['title'])->toBe('Piña añeja')
        ->and(readFeedFile(FeedFiles::put('<?xml version="1.0" encoding="ISO-8859-1"?>'.$xml))['items'][0]['title'])->toBe('Piña añeja');
});

it('una letra cortada a la mitad no daña las demás', function () {
    $tsv = "id\ttitle\tdescription\tprice\n1\tPiña añeja\tMuy buena para el caf".substr('é', 0, 1)."\t15.00 USD\n2\tCafé molido\tDel Huila, con aroma a azúcar\t9.00 USD\n";

    expect(array_column(readFeedFile(FeedFiles::put($tsv))['items'], 'title'))->toBe(['Piña añeja', 'Café molido']);
});

it('una letra invisible que el XML no permite no daña el archivo', function () {
    $xml = str_replace('Tenis', "Te\x0Bnis\x1F", FeedFiles::rss([FeedFiles::item('1', 'Tenis')]));

    expect(readFeedFile(FeedFiles::put($xml))['items'][0]['title'])->toBe('Te nis');
});

it('un archivo hecho para hacer daño no pasa', function (string $content) {
    expect(feedProblemOf(fn () => readFeedFile(FeedFiles::put($content)))?->reason)->toBe('unsafe_file');
})->with([
    'entidades que se multiplican' => '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY a "ja"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;"><!ENTITY c "&b;&b;&b;&b;&b;&b;&b;&b;&b;&b;">]><rss><channel><item><title>&c;</title></item></channel></rss>',
    'un archivo del servidor' => '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&x;</title></item></channel></rss>',
    'una definición de afuera' => '<?xml version="1.0"?><!-- hola --> <!DOCTYPE rss SYSTEM "http://10.0.0.1/x.dtd"><rss><channel><item><title>x</title></item></channel></rss>',
]);

it('un comprimido que crece sin fin se corta en el tope, sin tenerlo entero', function () {
    $big = str_repeat('0', 3_000_000);
    $before = memory_get_peak_usage();

    expect(feedProblemOf(fn () => readFeedFile(FeedFiles::put((string) gzencode($big)), 1_000_000))?->reason)->toBe('too_big')
        ->and(feedProblemOf(fn () => readFeedFile(FeedFiles::zip(['a.xml' => $big]), 1_000_000))?->reason)->toBe('too_big')
        ->and(feedProblemOf(fn () => readFeedFile(FeedFiles::put($big), 1_000_000))?->reason)->toBe('too_big')
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(20_000_000);
});

it('dice qué llegó cuando no es un archivo de productos', function (string $content, string $reason) {
    expect(feedProblemOf(fn () => readFeedFile(FeedFiles::put($content)))?->reason)->toBe($reason);
})->with([
    'una página' => ["<!DOCTYPE html>\n<html><head><title>Mi tienda</title></head><body>Hola</body></html>", 'page'],
    'una página sin decirlo' => ['<html lang="es"><body>Hola</body></html>', 'page'],
    'nada' => ['', 'empty'],
    'solo espacios' => ["  \n \n", 'empty'],
    'un JSON' => ['{"products":[]}', 'unknown_format'],
    'un PDF' => ["%PDF-1.7\n%\xE2\xE3", 'unknown_format'],
    'un Excel viejo' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 200), 'excel'],
    'un texto cualquiera' => ["Hola, estos son mis productos\nTenis\nGorra\n", 'no_columns'],
    'un texto sin el nombre' => ["id\tprice\n1\t15.00 USD\n", 'no_columns'],
    'un XML de otra cosa' => ['<?xml version="1.0"?><urlset><url><loc>https://mitienda.com</loc></url></urlset>', 'unknown_format'],
    'un catálogo sin productos' => ['<?xml version="1.0"?><rss xmlns:g="http://base.google.com/ns/1.0"><channel><title>Mi tienda</title></channel></rss>', 'empty'],
    'un texto sin productos' => ["id\ttitle\tprice\n", 'empty'],
]);

it('reconoce un libro de Excel y pide otro formato', function () {
    expect(feedProblemOf(fn () => readFeedFile(FeedFiles::zip(['[Content_Types].xml' => '<x/>', 'xl/workbook.xml' => '<x/>'])))?->reason)->toBe('excel');
});

it('un archivo cortado a la mitad no cuenta como completo', function () {
    $rss = FeedFiles::rss(array_map(fn (int $i) => FeedFiles::item((string) $i, 'Producto '.$i), range(1, 40)));
    $tsv = "id\ttitle\tprice\n".implode("\n", array_map(fn (int $i) => "{$i}\tProducto {$i}\t15.00 USD", range(1, 40)));
    $cut = feedProblemOf(fn () => readFeedFile(FeedFiles::put(substr($rss, 0, intdiv(strlen($rss), 2)))));

    expect($cut?->reason)->toBe('broken')->and($cut->params['line'])->toBeGreaterThan(5)
        ->and(feedProblemOf(fn () => readFeedFile(FeedFiles::put(substr($tsv, 0, 500))))?->reason)->toBe('broken')
        ->and(feedProblemOf(fn () => readFeedFile(FeedFiles::put(substr((string) gzencode($rss), 0, 200))))?->reason)->toBe('broken')
        ->and(feedProblemOf(fn () => readFeedFile(FeedFiles::put(substr((string) file_get_contents(FeedFiles::zip(['a.xml' => $rss])), 0, 300))))?->reason)->toBe('broken')
        // Completo, sin el salto del final: está bien.
        ->and(readFeedFile(FeedFiles::put($tsv))['items'])->toHaveCount(40);
});

it('dice el límite de productos', function () {
    $rss = FeedFiles::rss(array_map(fn (int $i) => FeedFiles::item((string) $i, 'Producto '.$i), range(1, 12)));

    expect(feedProblemOf(fn () => readFeedFile(FeedFiles::put($rss), most: 10))?->reason)->toBe('too_many')
        ->and(readFeedFile(FeedFiles::put($rss), most: 12)['items'])->toHaveCount(12);
});
