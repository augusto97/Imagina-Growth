<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Catalog;

use App\Domain\Commerce\Feed\FeedProblem;
use App\Domain\Commerce\Projectors\CatalogProjector;
use App\Domain\Commerce\Support\ProductPage;
use App\Domain\Sites\Models\Site;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Str;

/**
 * El catálogo que sale de un archivo de productos (0.95.0, docs/diseno/en-cualquier-web.md §4): lo que se leyó, un producto por renglón, convertido en
 * las mismas filas que deja WooCommerce en `products`. Una primera vuelta mira el archivo entero (qué moneda usa, con qué signo separa los
 * centavos, qué tallas son de un mismo producto, qué códigos se repiten) y la segunda arma las filas, de a una.
 *
 * - Lo que no se sabe no se inventa: sin precio, `price` queda en cero (como en WooCommerce) y sin existencias, `stock_status` en null.
 * - Un producto con tallas es uno solo (`variable`) con sus opciones (`variation`). El principal lleva su propio código (`g:` y el del grupo): el del
 *   grupo puede ser igual al de una talla.
 * - Lo que falta por saber sale en `question()`, de a una; lo que no se entendió, contado y con ejemplos, en `notes()`.
 */
final class FeedCatalog
{
    private const PARENT = 'g:';

    /** Los datos que cambian de una opción a otra y cómo se llaman; los dos últimos solo describen. */
    private const OPTIONS = ['size' => 'Talla', 'color' => 'Color', 'material' => 'Material', 'pattern' => 'Estampado', 'variant' => 'Opción', 'gender' => 'Género', 'age_group' => 'Edad'];

    private const SAYS = ['female' => 'Mujer', 'male' => 'Hombre', 'unisex' => 'Unisex', 'adult' => 'Adultos', 'kids' => 'Niños', 'infant' => 'Bebés', 'toddler' => 'Niños pequeños', 'newborn' => 'Recién nacidos'];

    private const NOTES = ['no_price', 'repeated', 'unnamed', 'no_link', 'no_image', 'offer_dates', 'no_stock'];

    /** Con más votos que esto por cada uno en contra, ya se sabe con qué signo separa los centavos. */
    private const SURE = 20;

    /** @var resource */
    private $in;

    /** @var list<int|list<int>> dónde empieza cada producto; con varias opciones, dónde cada una */
    private array $order = [];

    /** @var array<int, string> el código con el que se guarda cada uno, por dónde empieza */
    private array $ids = [];

    /** @var array<int, string> el nombre de cada producto con opciones y su código, por dónde empieza el primero */
    private array $names = [];

    /** @var array<string, array{count: int, examples: list<string>}> */
    private array $notes = [];

    /** @var array<string, int> */
    private array $currencies = [];

    /** @var array<string, array{name: string, parent: string|null}> */
    private array $categories = [];

    /** @var array{key: string, name: string, raw: string, sign?: string, currency?: string}|null */
    private ?array $question = null;

    private ?string $currency = null;

    private ?string $decimal = null;

    private ?CarbonImmutable $offerAt = null;

    /** @var array<string, int> */
    private array $hosts = [];

    private int $linked = 0;

    public int $items = 0;

    private readonly FeedLink $links;

    private function __construct(string $path, Site $site, private readonly FeedAnswers $answers, private readonly CarbonImmutable $now)
    {
        $this->in = fopen($path, 'rb') ?: throw new FeedProblem('unreadable');
        $this->links = new FeedLink($site);
        $this->survey();
    }

    /** @param  string  $path  un producto por renglón, escrito con `line()` */
    public static function open(string $path, Site $site, FeedAnswers $answers, CarbonImmutable $now): self
    {
        return new self($path, $site, $answers, $now);
    }

    /** @param  array<string, string>  $item */
    public static function line(array $item): string
    {
        return json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
    }

    public function __destruct()
    {
        fclose($this->in);
    }

    /** Cuántos productos son: las tallas de uno cuentan como uno. */
    public function products(): int
    {
        return count($this->order);
    }

    /**
     * Lo que hay que preguntarle al dueño antes de usarlo, o null.
     *
     * @return array{key: string, name: string, raw: string, sign?: string, currency?: string}|null
     */
    public function question(): ?array
    {
        return $this->question;
    }

    /** @return array<string, int> cuántos productos del archivo hay en cada moneda, la más usada primero */
    public function currencies(): array
    {
        return $this->currencies;
    }

    /** @return array<string, array{count: int, examples: list<string>}> lo que no se entendió, después de recorrer `rows()` */
    public function notes(): array
    {
        return array_filter(array_replace(array_fill_keys(self::NOTES, null), $this->notes));
    }

    /** @return array<string, array{name: string, parent: string|null}> por código, después de recorrer `rows()` */
    public function categories(): array
    {
        return $this->categories;
    }

    /** Cuándo empieza o termina la próxima oferta: a esa hora hay que volver a armar el catálogo aunque el archivo no cambie. */
    public function offerAt(): ?CarbonImmutable
    {
        return $this->offerAt;
    }

    /** A qué otra web llevan casi todos los enlaces, si no es la suya: quizá es el archivo de otra tienda. */
    public function otherHost(): ?string
    {
        arsort($this->hosts);
        $host = array_key_first($this->hosts);

        return $host !== null && array_sum($this->hosts) * 2 > $this->linked ? $host : null;
    }

    /**
     * Las filas de `products`, sin la web ni la fecha. El producto con opciones va después de ellas.
     *
     * @return Generator<int, array<string, string|null>>
     */
    public function rows(): Generator
    {
        $kept = array_intersect_key($this->notes, ['repeated' => 1, 'unnamed' => 1]);
        [$this->notes, $this->categories, $this->offerAt, $this->hosts, $this->linked] = [$kept, [], null, [], 0];
        foreach ($this->order as $at) {
            if (is_int($at)) {
                $row = $this->row($this->item($at), $this->ids[$at]);
                $this->look($row);
                yield self::sealed($row);
            } else {
                yield from $this->group($at);
            }
        }
    }

    /**
     * La primera vuelta. De los productos de un mismo grupo guarda lo que comparten sus nombres y su página: si no comparten nada, alguien usó el
     * campo para otra cosa (una colección, una oferta) y cada uno es un producto aparte.
     */
    private function survey(): void
    {
        $seen = $groups = $doubts = $order = [];
        $votes = ['.' => 0, ',' => 0];
        $bare = null;
        while (($at = ftell($this->in)) !== false && ($line = fgets($this->in)) !== false) {
            $item = self::decode($line);
            $this->items++;
            $name = FeedText::line($item['title'] ?? null, 300);
            $raw = self::id($item, $name);
            if ($name === '') {
                $this->note('unnamed', $raw);

                continue;
            }
            $key = self::fold($raw);
            if (($seen[$key] ?? null) === $raw) {
                $this->note('repeated', $name);

                continue;
            }
            // La base no distingue «Ab» de «aB»: el segundo lleva una marca.
            $this->ids[$at] = self::code(str_starts_with($raw, self::PARENT) ? 'i:'.$raw : $raw, isset($seen[$key]) ? $raw : null);
            $seen[$key] ??= $raw;

            foreach (['price', 'sale_price'] as $field) {
                $money = FeedMoney::read($item[$field] ?? null);
                if ($money->decimal !== null) {
                    $votes[$money->decimal]++;
                }
                if (! $money->has()) {
                    continue;
                }
                $currency = $money->currency ?? FeedMoney::read('1 '.($item['currency'] ?? ''))->currency;
                if ($field === 'price' || ! isset($item['price'])) {
                    $currency !== null ? $this->currencies[$currency] = ($this->currencies[$currency] ?? 0) + 1 : $bare ??= ['name' => $name, 'raw' => (string) $item[$field]];
                }
                if ($money->doubt !== null) {
                    $doubts[$currency ?? ''] ??= ['name' => $name, 'raw' => (string) $item[$field], 'sign' => $money->doubt];
                }
            }

            $group = isset($item['group']) ? self::fold($item['group']) : '';
            if ($group === '') {
                $order[] = $at;

                continue;
            }
            $page = ProductPage::key($this->links->clean($item['link'] ?? null));
            if (! isset($groups[$group])) {
                $order[] = $group;
                $groups[$group] = ['at' => [$at], 'code' => self::code(self::PARENT.$item['group']), 'name' => $name, 'cut' => false, 'page' => $page];
            } else {
                $groups[$group]['at'][] = $at;
                $groups[$group]['cut'] = $groups[$group]['cut'] || $groups[$group]['name'] !== $name;
                $groups[$group]['name'] = self::shared($groups[$group]['name'], $name);
                $groups[$group]['page'] = $groups[$group]['page'] === $page ? $page : null;
            }
        }
        foreach ($order as $entry) {
            if (is_int($entry)) {
                $this->order[] = $entry;

                continue;
            }
            $group = $groups[$entry];
            $name = $group['cut'] ? self::withoutTail($group['name']) : $group['name'];
            if (count($group['at']) === 1 || (mb_strlen($name) < 3 && $group['page'] === null)) {
                array_push($this->order, ...$group['at']);
            } else {
                $this->order[] = $group['at'];
                $this->names[$group['at'][0]] = $group['code']."\n".(mb_strlen($name) < 3 ? '' : $name);
            }
        }
        arsort($this->currencies);
        $this->currency = $this->answers->currency ?? (count($this->currencies) === 1 ? (string) array_key_first($this->currencies) : null);
        $this->decimal = $this->answers->decimal ?? match (true) {
            $votes['.'] > $votes[','] * self::SURE => '.',
            $votes[','] > $votes['.'] * self::SURE => ',',
            default => null,
        };
        if ($bare !== null && $this->currency === null) {
            $this->question = ['key' => 'currency'] + $bare;
        } elseif ($this->decimal === null) {
            foreach ($doubts as $currency => $doubt) {
                $currency = $currency === '' ? (string) $this->currency : (string) $currency;
                if (FeedMoney::read($doubt['raw'])->amount(currency: $currency) === null) {
                    $this->question = ['key' => 'decimal'] + $doubt + ['currency' => $currency];
                    break;
                }
            }
        }
    }

    /**
     * Las opciones de un producto y él mismo: su precio es el de la más barata que se pueda comprar, y sus tallas y colores van juntos.
     *
     * @param  list<int>  $places
     * @return Generator<int, array<string, string|null>>
     */
    private function group(array $places): Generator
    {
        [$code, $name] = explode("\n", $this->names[$places[0]], 2);
        $parent = null;
        $specs = $cheapest = $stock = [];
        foreach ($places as $at) {
            $item = $this->item($at);
            $row = $this->row($item, $this->ids[$at], describe: $parent === null || $parent['description'] === null);
            $options = self::options($item);
            foreach ($options as $label => $value) {
                $specs[$label][$value] = true;
            }
            $parent ??= ['external_id' => $code, 'type' => 'variable', 'name' => $name !== '' ? $name : $row['name'], 'sku' => null, 'gtin' => null, 'permalink' => FeedLink::withoutVariant($row['permalink'])] + $row;
            foreach (['image_url', 'description', 'brand', 'tags', 'permalink', 'page_key'] as $field) {
                $parent[$field] ??= $row[$field];
            }
            $parent['category_ids'] = $parent['category_ids'] === '[]' ? $row['category_ids'] : $parent['category_ids'];
            $stock[$row['stock_status'] ?? ''] = true;
            if ((float) $row['price'] > 0 && ($cheapest === [] || $row['currency'] === $cheapest['currency']) && ($cheapest === [] || self::better($row, $cheapest))) {
                $cheapest = $row;
            }
            $title = $row['name'] === $parent['name'] || isset($item['variant']) ? $row['name'].(($own = implode(', ', self::choices($item))) !== '' ? ' - '.$own : '') : $row['name'];
            yield self::sealed(['parent_external_id' => $code, 'type' => 'variation', 'name' => mb_substr((string) $title, 0, 300), 'description' => null, 'tags' => null] + $row);
        }
        $parent = ['price' => $cheapest['price'] ?? '0.00', 'regular_price' => $cheapest['regular_price'] ?? null, 'sale_price' => $cheapest['sale_price'] ?? null, 'currency' => $cheapest['currency'] ?? $parent['currency'] ?? $this->currency,
            'stock_status' => match (true) {
                isset($stock['instock']) => 'instock',
                isset($stock['']) => null, // de alguna no se sabe: no se dice que está agotado
                isset($stock['onbackorder']) => 'onbackorder',
                default => 'outofstock',
            }, 'stock_qty' => null, 'specs' => self::lines(array_map(fn (array $values): string => implode(', ', array_map(strval(...), array_slice(array_keys($values), 0, 60))), $specs))] + (array) $parent;
        $this->look($parent);
        yield self::sealed($parent);
    }

    /**
     * @param  array<string, string>  $item
     * @return array<string, string|null>
     */
    private function row(array $item, string $code, bool $describe = true): array
    {
        $prices = $this->prices($item);
        $link = $this->links->clean($item['link'] ?? null);
        $gtin = CatalogProjector::gtin($item['gtin'] ?? null);

        return [
            'external_id' => $code, 'parent_external_id' => null, 'type' => 'simple',
            'sku' => ($sku = FeedText::line($item['sku'] ?? null, 100)) !== '' ? $sku : null,
            'name' => FeedText::line($item['title'] ?? null, 300),
            'permalink' => $link, 'page_key' => ProductPage::key($link), 'image_url' => FeedLink::image($item['image'] ?? null),
            'category_ids' => json_encode($this->category($item), JSON_THROW_ON_ERROR),
            'brand' => ($brand = FeedText::line($item['brand'] ?? null, 120)) !== '' ? $brand : null, 'gtin' => $gtin,
            'price' => $prices['price'], 'regular_price' => $prices['regular'], 'sale_price' => $prices['sale'], 'currency' => $prices['currency'],
            'stock_status' => FeedAvailability::of($item['availability'] ?? null, $item['qty'] ?? null),
            'stock_qty' => is_numeric($item['qty'] ?? null) && (float) $item['qty'] >= 0 && (float) $item['qty'] < 10_000_000 ? number_format((float) $item['qty'], 2, '.', '') : null,
            'description' => $describe ? FeedText::plain($item['description'] ?? null, 1500) : null,
            'specs' => self::lines(self::options($item)),
            'tags' => ($tags = FeedText::line($item['tags'] ?? null, 2000)) !== '' ? $tags : null,
            'status' => 'publish',
        ];
    }

    /**
     * El precio que vale hoy. La oferta solo cuenta en sus fechas y si es menor que el normal.
     *
     * @param  array<string, string>  $item
     * @return array{price: string, regular: string|null, sale: string|null, currency: string|null}
     */
    private function prices(array $item): array
    {
        $column = isset($item['currency']) ? FeedMoney::read('1 '.$item['currency'])->currency : null;
        [$normal, $offer] = [FeedMoney::read($item['price'] ?? null), FeedMoney::read($item['sale_price'] ?? null)];
        $currency = $normal->currency ?? $column ?? $offer->currency ?? $this->currency;
        $regular = $normal->amount($this->decimal, $currency);
        $sale = $offer->currency === null || $offer->currency === $currency ? $offer->amount($this->decimal, $currency) : null;
        if ($sale !== null) {
            $dates = FeedOffer::at($item['sale_dates'] ?? null, $this->now);
            if (! $dates->understood) {
                $this->note('offer_dates', FeedText::line($item['title'] ?? null, 300));
            }
            if ($dates->changes !== null && ($this->offerAt === null || $dates->changes->lt($this->offerAt))) {
                $this->offerAt = $dates->changes;
            }
            $sale = $dates->on && ($regular === null || (float) $sale < (float) $regular) ? $sale : null;
        }
        if ($currency === null || ($regular === null && $sale === null)) {
            return ['price' => '0.00', 'regular' => null, 'sale' => null, 'currency' => $currency];
        }

        return ['price' => $sale ?? (string) $regular, 'regular' => $regular, 'sale' => $regular === null ? null : $sale, 'currency' => $currency];
    }

    /**
     * Sus categorías, de la más general a la suya: «Calzado > Tenis».
     *
     * @param  array<string, string>  $item
     * @return list<string>
     */
    private function category(array $item): array
    {
        $path = $item['category'] ?? '';
        if ($path === '' && ! is_numeric($item['google_category'] ?? '')) {
            $path = $item['google_category'] ?? '';
        }
        $path = FeedText::line($path, 1000);
        // Varias rutas en un mismo dato («Ropa > Mujer, Ropa > Ofertas»): vale la primera.
        $path = substr_count($path, '>') > 1 && preg_match('/^([^,]*>[^,]*),.*>/u', $path, $m) === 1 ? $m[1] : $path;
        $ids = [];
        $walked = '';
        $parent = null;
        foreach (array_slice(array_filter(array_map(trim(...), explode('>', $path)), fn (string $n): bool => $n !== '' && preg_match('/^(home|inicio|all|todos)$/i', $n) !== 1), 0, 6) as $name) {
            $walked .= '>'.mb_strtolower($name);
            $id = 'c'.substr(sha1($walked), 0, 31);
            $this->categories[$id] ??= ['name' => mb_substr($name, 0, 200), 'parent' => $parent];
            $ids[] = $parent = $id;
        }

        return $ids;
    }

    /** @param  array<string, string|null>  $row  lo que la persona debe saber de este producto antes de usar el archivo */
    private function look(array $row): void
    {
        $name = (string) $row['name'];
        // Con una pregunta sin responder el precio está, pero no se sabe leer: no es que falte.
        if ((float) $row['price'] <= 0 && $this->question === null) {
            $this->note('no_price', $name);
        }
        if ($row['permalink'] === null) {
            $this->note('no_link', $name);
        } else {
            $this->linked++;
            $host = (string) parse_url($row['permalink'], PHP_URL_HOST);
            if (! $this->links->owns($host)) {
                $this->hosts[$host] = ($this->hosts[$host] ?? 0) + 1;
            }
        }
        if ($row['image_url'] === null) {
            $this->note('no_image', $name);
        }
        if ($row['stock_status'] === null) {
            $this->note('no_stock', $name);
        }
    }

    private function note(string $key, string $example): void
    {
        $this->notes[$key] ??= ['count' => 0, 'examples' => []];
        $this->notes[$key]['count']++;
        if (count($this->notes[$key]['examples']) < 2 && $example !== '') {
            $this->notes[$key]['examples'][] = mb_substr($example, 0, 120);
        }
    }

    /** @return array<string, string> */
    private function item(int $at): array
    {
        fseek($this->in, $at);

        return self::decode((string) fgets($this->in));
    }

    /** @return array<string, string> */
    private static function decode(string $line): array
    {
        $item = json_decode($line, true);

        return is_array($item) ? array_map(strval(...), array_filter($item, is_scalar(...))) : [];
    }

    /**
     * Cómo es: su talla, su color, su material y para quién.
     *
     * @param  array<string, string>  $item
     * @return array<string, string>
     */
    private static function options(array $item): array
    {
        $out = [];
        foreach (self::OPTIONS as $field => $label) {
            $value = FeedText::line($item[$field] ?? null, 120);
            if ($value !== '') {
                $out[$label] = $field === 'gender' || $field === 'age_group' ? self::SAYS[strtolower($value)] ?? $value : $value;
            }
        }

        return $out;
    }

    /**
     * Lo que se elige entre las opciones de un mismo producto.
     *
     * @param  array<string, string>  $item
     * @return array<string, string>
     */
    private static function choices(array $item): array
    {
        return array_diff_key(self::options($item), [self::OPTIONS['gender'] => 1, self::OPTIONS['age_group'] => 1]);
    }

    /** @param  array<string, string>  $values */
    private static function lines(array $values): ?string
    {
        $lines = array_map(fn (string $label, string $value): string => $label.': '.$value, array_keys($values), $values);

        return $lines === [] ? null : mb_substr(implode("\n", $lines), 0, 8000);
    }

    /**
     * ¿Conviene más esa opción para decir «desde»? La que se puede comprar antes que la agotada, y la más barata.
     *
     * @param  array<string, string|null>  $row
     * @param  array<string, string|null>  $than
     */
    private static function better(array $row, array $than): bool
    {
        $out = fn (array $r): int => $r['stock_status'] === 'outofstock' ? 1 : 0;

        return [$out($row), (float) $row['price']] < [$out($than), (float) $than['price']];
    }

    /** @param  array<string, string>  $item */
    private static function id(array $item, string $name): string
    {
        foreach (['id', 'sku'] as $field) {
            if (trim($item[$field] ?? '') !== '') {
                return trim($item[$field]);
            }
        }

        return 'u:'.sha1(isset($item['link']) ? (ProductPage::key($item['link']) ?? $item['link']) : $name);
    }

    /** Un código que cabe en `external_id`; con `$twin`, distinto del que se le parece. */
    private static function code(string $raw, ?string $twin = null): string
    {
        $code = $twin === null ? $raw : mb_substr($raw, 0, 50).'~'.substr(sha1($twin), 0, 8);

        return mb_strlen($code) > 64 ? mb_substr($code, 0, 23).'~'.sha1($code) : $code;
    }

    /** Como compara la base: sin mayúsculas ni tildes. */
    public static function fold(string $id): string
    {
        return strtolower(trim(preg_match('/[\x80-\xFF]/', $id) === 1 ? Str::ascii($id) : $id));
    }

    /** Lo que comparten dos nombres desde el comienzo, sin partir una palabra. */
    private static function shared(string $a, string $b): string
    {
        if ($a === $b) {
            return $a;
        }
        $same = strspn($a ^ $b, "\0");
        $cut = mb_strcut($a, 0, $same, 'UTF-8');
        $ends = fn (string $whole): bool => preg_match('/^(?:$|[\s\-–—,\/|(:])/u', substr($whole, strlen($cut))) === 1;
        if (! $ends($a) || ! $ends($b)) {
            $cut = (string) preg_replace('/[^\s]+$/u', '', $cut);
        }

        return $cut;
    }

    /** «Tenis negros - talla» → «Tenis negros». */
    private static function withoutTail(string $name): string
    {
        return (string) preg_replace('/(?:[\s\-–—,\/|(:·•]+(?:talla|size|color|tamaño|material|opci[oó]n|de|en|x|n[°º])?)+$/iu', '', $name.' ');
    }

    /**
     * Con la huella de su contenido: si es la misma, no se vuelve a escribir.
     *
     * @param  array<string, string|null>  $row
     * @return array<string, string|null>
     */
    private static function sealed(array $row): array
    {
        ksort($row);

        return $row + ['content_hash' => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))];
    }
}
