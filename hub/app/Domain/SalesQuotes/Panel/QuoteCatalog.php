<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Panel;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Models\Product;
use App\Domain\SalesQuotes\Support\QuoteLines;
use App\Support\Money\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Lo que se puede poner en un renglón (0.92.0): los productos publicados del catálogo que el hub ya tiene y los servicios de la agenda, con el
 * precio de hoy (el de oferta, si está en oferta). La base compara sin tildes ni mayúsculas.
 *
 * Un producto con variaciones no trae precio: el de la tienda es «desde» y no sirve para cotizar. Se elige cuál (`options`) y cada una trae
 * el suyo. El de otra moneda tampoco: lo escribe una persona (`QuoteLines::price`).
 *
 * @phpstan-type Found array{kind: 'product'|'service', id: string, name: string, option: string|null, price: string|null, was: string|null, from: string|null, image: string|null, in_stock: bool, options: bool}
 */
final class QuoteCatalog
{
    private const PRODUCTS = 12;

    private const SERVICES = 6;

    /** Con más, se busca escribiendo. */
    private const OPTIONS = 100;

    /** Palabras que no dicen qué producto es. */
    private const EMPTY_WORDS = ['de', 'del', 'la', 'las', 'el', 'los', 'un', 'una', 'unos', 'unas', 'para', 'por', 'con', 'sin', 'en', 'al', 'lo', 'mi', 'su', 'the', 'of', 'y', 'o', 'e', 'que'];

    /** @return list<Found> primero los servicios, después lo que más se vende */
    public function search(string $q, string $currency): array
    {
        $words = array_slice(self::words($q), 0, 6);
        $services = $this->matching(BookingService::query()->where('active', true), $words, ['name'])->orderBy('name')->limit(self::SERVICES)->get();
        $code = trim($q);
        $products = self::published()->where(function (Builder $w) use ($words, $code): void {
            $w->where(fn (Builder $x) => $this->matching($x->whereNull('parent_external_id'), $words, ['name', 'brand', 'sku']));
            if ($code !== '') {
                // La referencia exacta de una variación la trae a ella.
                $w->orWhere('sku', $code);
            }
        })->orderByDesc('purchases_30d')->orderBy('name')->limit(self::PRODUCTS)->get();

        return [...array_map(fn (BookingService $s) => self::service($s, $currency), array_values($services->all())), ...array_map(fn (Product $p) => self::product($p, $currency), array_values($products->all()))];
    }

    /** @return list<Found> cada opción de un producto con variaciones; `option` es lo que la distingue */
    public function options(Product $parent, string $currency): array
    {
        return array_map(fn (Product $v) => ['option' => self::option($parent, $v)] + self::product($v, $currency), array_values($this->variations($parent)->all()));
    }

    /**
     * El que mejor calza con lo que pidieron, para proponerlo. Solo si dice todo lo que se buscó: uno que se parece a medias no es el que
     * pidieron, y su precio tampoco. `similar`: cuántos otros también lo dicen todo. Null si no hay ninguno.
     *
     * @param  string  $more  otros datos que ayudan a elegir la variación («roja, talla M»)
     * @return array{found: Found, similar: int}|null
     */
    public function best(string $search, string $more, string $currency): ?array
    {
        $words = self::words($search);
        if ($words === []) {
            return null;
        }
        $rows = collect([...$this->matching(BookingService::query()->where('active', true), $words, ['name'])->limit(20)->get(),
            ...$this->matching(self::published()->whereNull('parent_external_id'), $words, ['name', 'brand', 'sku'])->orderByDesc('purchases_30d')->limit(20)->get()]);
        // El que se llama igual gana; si no, el que más se vende (los servicios, por su orden).
        $exact = $rows->first(fn (Model $m) => self::plain((string) $m->getAttribute('name')) === self::plain($search));
        $row = $exact ?? $rows->first();
        if ($row === null) {
            return null;
        }
        $similar = $exact !== null ? 0 : $rows->count() - 1;
        if ($row instanceof BookingService) {
            return ['found' => self::service($row, $currency), 'similar' => $similar];
        }
        /** @var Product $row */
        if (! self::variable($row)) {
            return ['found' => self::product($row, $currency), 'similar' => $similar];
        }
        $wanted = self::words($search.' '.$more, 1);
        $picked = $this->variations($row)->filter(function (Product $v) use ($row, $wanted): bool {
            $own = self::words(self::option($row, $v), 1);

            return $own !== [] && array_diff($own, $wanted) === [];
        });

        return ['found' => self::product($picked->count() === 1 ? $picked->sole() : $row, $currency), 'similar' => $similar];
    }

    /** @return Found */
    public static function product(Product $p, string $currency): array
    {
        $price = QuoteLines::price($p, $currency);
        $regular = $p->getAttribute('regular_price');
        $variable = self::variable($p);
        $image = $p->getAttribute('image_url');

        return [
            'kind' => 'product', 'id' => $p->publicId(), 'name' => self::name($p), 'option' => null, 'price' => $variable ? null : $price,
            'was' => ! $variable && $price !== null && is_numeric($regular) && (float) $regular > (float) $price ? Decimal::of((string) $regular) : null,
            'from' => $variable ? $price : null, 'image' => is_string($image) && $image !== '' ? $image : null, 'in_stock' => $p->getAttribute('stock_status') !== 'outofstock', 'options' => $variable,
        ];
    }

    /** @return Found */
    private static function service(BookingService $s, string $currency): array
    {
        return ['kind' => 'service', 'id' => $s->publicId(), 'name' => $s->name, 'option' => null, 'price' => QuoteLines::price($s, $currency), 'was' => null, 'from' => null, 'image' => null, 'in_stock' => true, 'options' => false];
    }

    /** @return Builder<Product> lo publicado que se puede vender suelto (un grupo de productos no tiene precio) */
    private static function published(): Builder
    {
        return Product::query()->whereNull('deleted_at')->where('status', 'publish')->where('type', '!=', 'grouped');
    }

    /** @return Collection<int, Product> */
    private function variations(Product $parent): Collection
    {
        return self::published()->where('site_id', $parent->site_id)->where('parent_external_id', $parent->external_id)->orderBy('id')->limit(self::OPTIONS)->get()->toBase();
    }

    private static function variable(Product $p): bool
    {
        return str_starts_with((string) $p->getAttribute('type'), 'variable');
    }

    /** Lo que la variación agrega al nombre del producto: «Camiseta - Roja, M» → «Roja, M». */
    private static function option(Product $parent, Product $variation): string
    {
        $rest = Str::after(self::name($variation), self::name($parent));

        return trim((string) preg_replace('/^[\s\-–—:,|]+/u', '', $rest)) ?: self::name($variation);
    }

    private static function name(Product $p): string
    {
        return trim((string) $p->getAttribute('name'));
    }

    /**
     * Con todas las palabras, en cualquier orden y columna.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  list<string>  $words
     * @param  list<string>  $columns
     * @return Builder<T>
     */
    private function matching(Builder $query, array $words, array $columns): Builder
    {
        foreach ($words as $word) {
            $query->where(function (Builder $w) use ($columns, $word): void {
                foreach ($columns as $column) {
                    $w->orWhere($column, 'like', '%'.$word.'%');
                }
            });
        }

        return $query;
    }

    /**
     * Las palabras que dicen qué es, sin tildes y en singular: «Pinturas blancas de 1 galón» → pintura, blanca, 1, galon.
     *
     * @return list<string>
     */
    private static function words(string $text, int $min = 2): array
    {
        $words = array_filter(explode(' ', self::plain($text)), fn (string $w) => (mb_strlen($w) >= $min || is_numeric($w)) && ($min === 1 || ! in_array($w, self::EMPTY_WORDS, true)));

        return array_values(array_unique(array_map(self::singular(...), $words)));
    }

    /** Alcanza con quitar el plural: se busca por pedazos, así «galon» encuentra «galones» y «Galón». */
    private static function singular(string $word): string
    {
        return match (true) {
            mb_strlen($word) < 4 || is_numeric($word) => $word,
            preg_match('/[^aeiou]es$/', $word) === 1 => mb_substr($word, 0, -2),
            preg_match('/[aeiou]s$/', $word) === 1 => mb_substr($word, 0, -1),
            default => $word,
        };
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }
}
