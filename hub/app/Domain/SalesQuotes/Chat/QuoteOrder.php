<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Chat;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Feed\Support\FeedAge;
use App\Domain\Commerce\Feed\Support\FeedDate;
use App\Domain\Commerce\Feed\Support\FeedLookup;
use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteItem;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Domain\SalesQuotes\Support\QuoteLines;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\SalesQuotes\Totals\QuoteLine;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use Illuminate\Support\Collection;

/**
 * Lo que la IA quiere cotizar, con el precio de cada cosa (0.92.0, docs/diseno/venta-en-el-chat.md §2.5). La IA solo dice **qué y cuánto**:
 * el precio lo pone aquí el hub con lo que dicen el catálogo y la agenda, y lo que no está en ninguno queda sin precio para que lo escriba
 * una persona. No hay por dónde entre un precio ni un descuento de la IA, tampoco si el cliente se lo pide.
 *
 * Los impuestos, el anticipo, las condiciones y cuántos días vale salen de los ajustes y de la última que mandó el negocio, como en
 * cualquier cotización nueva. Si cambia una que la persona ya tiene, lo que sigue en ella conserva su precio y su detalle.
 *
 * @phpstan-type Row array{ref: string, name: string, quantity: string, price: string|null, source: 'catalog'|'service'|'ai', product_id: string|null, service_id: string|null, review: string|null}
 */
final readonly class QuoteOrder
{
    /** Más cosas que estas las cotiza una persona. */
    public const MAX_LINES = 20;

    /** De cuántas opciones de un producto se le puede preguntar a la persona. */
    private const MAX_OPTIONS = 20;

    /** El código de un producto: un número en WooCommerce, el que le puso la tienda si salió de su archivo (0.95.0). */
    private const CODE = 64;

    /**
     * @param  list<string>  $review  por qué la tiene que ver el equipo, aunque el agente las mande solo. Un precio que falta se ve en su renglón
     */
    private function __construct(public QuoteInput $input, public string $currency, public array $review) {}

    /**
     * Cada cosa que pide, con su precio de hoy; o qué le falta a la IA para armarla.
     *
     * @param  array<array-key, mixed>  $wants  `{product_id, variation_id, service_id, name, quantity}` de cada una
     * @return array{0: list<Row>, 1: array<string, mixed>|null}
     */
    public static function rows(Workspace $ws, ?Site $site, array $wants): array
    {
        $wants = array_values(array_filter($wants, 'is_array'));
        if ($wants === [] || count($wants) > self::MAX_LINES) {
            return self::missing($wants === [] ? 'Falta decir qué va en la cotización.' : 'Son muchas cosas para armarla por aquí: pasa el chat al equipo para que la haga una persona (needs_person).');
        }
        $currency = strtoupper($ws->currency ?: 'COP');
        [$products, $options] = self::catalog($site, $wants);
        $feed = FeedLookup::feed($site);
        $services = BookingService::query()->where('workspace_id', $ws->id)->where('active', true)
            ->whereIn('id', array_filter(array_map(fn (array $w): ?string => PrefixedId::decode(BookingService::ID_PREFIX, self::text($w['service_id'] ?? null, 40)), $wants)))->get()->keyBy(fn (BookingService $s): string => $s->publicId());
        $rows = $unknown = $choose = [];
        foreach ($wants as $want) {
            $quantity = self::quantity($want['quantity'] ?? null);
            // La opción que eligió, si el producto las tiene; si no, el producto; si no, un servicio de la agenda; y si no, lo que dice su nombre.
            $id = self::text($want['variation_id'] ?? null, self::CODE) ?: self::text($want['product_id'] ?? null, self::CODE);
            $serviceId = $id === '' ? self::text($want['service_id'] ?? null, 40) : '';
            [$product, $service, $name] = [$products->get($id), $services->get($serviceId), self::text($want['name'] ?? null, 200)];
            $has = $product !== null ? $options->get((string) $product->external_id) : null;
            if ($has !== null && $has->count() === 1) {
                [$product, $has] = [$has->first(), null];
            }
            if ($product === null && $service === null && $id.$serviceId !== '') {
                $unknown[] = $id.$serviceId;
            } elseif ($product === null && $service === null && $name === '') {
                return self::missing('Falta decir qué es una de las cosas: usa el product_id, el service_id o su nombre.');
            } elseif ($quantity === null) {
                return self::missing('Falta saber cuánto quiere de «'.($product?->getAttribute('name') ?? $service->name ?? $name).'»: pregúntale y vuelve a usar la herramienta con la lista completa.');
            } elseif ($product !== null && $has !== null) {
                $choose[] = ['product' => (string) $product->getAttribute('name'), 'options' => self::options($product, $has, $currency)];
            } else {
                $rows[] = match (true) {
                    $product !== null => self::fromCatalog($product, $quantity, $currency, $ws, $feed),
                    $service !== null => ['ref' => 'service:'.$service->publicId(), 'name' => $service->name, 'quantity' => $quantity, 'price' => QuoteLines::price($service, $currency), 'source' => 'service',
                        'product_id' => null, 'service_id' => $service->publicId(), 'review' => null],
                    default => ['ref' => 'name:'.mb_strtolower($name), 'name' => $name, 'quantity' => $quantity, 'price' => null, 'source' => 'ai', 'product_id' => null, 'service_id' => null, 'review' => null],
                };
            }
        }

        return match (true) {
            $unknown !== [] => self::missing('No existe lo que dice `unknown`: búscalo otra vez (search_products o list_booking_services) y usa su ID tal cual. Si no está, mándalo con su nombre en `name` y el equipo le pone el precio.', ['unknown' => $unknown]),
            $choose !== [] => self::missing('Falta saber cuál quiere: pregúntale con estas opciones y vuelve a usar la herramienta con la lista completa, poniendo su variation_id.', ['needs_option' => $choose]),
            default => [$rows, null],
        };
    }

    /**
     * La cotización con esas cosas: nueva, o la que la persona ya tiene con lo que cambió.
     *
     * @param  list<Row>  $rows
     */
    public static function of(Workspace $ws, array $rows, ?SalesQuote $was = null): self
    {
        $currency = $was->currency ?? strtoupper($ws->currency ?: 'COP');
        $base = $was !== null ? QuoteInput::of($was) : QuoteSettings::start($ws) + ['title' => null];
        /** @var list<array<string, mixed>> $had */
        $had = $was !== null ? $base['lines'] : [];
        $items = $was?->items->values();
        $lines = $review = [];
        foreach ($rows as $row) {
            $line = ['name' => $row['name'], 'quantity' => $row['quantity'], 'price' => $row['price'], 'source' => $row['source'], 'product_id' => $row['product_id'], 'service_id' => $row['service_id']];
            foreach ($had as $n => $before) {
                if (self::refOf($before) === $row['ref']) {
                    $line = ['quantity' => $row['quantity']] + $before;
                    $item = $items?->get($n);
                    // Le habían puesto otro precio o un descuento: con otra cantidad, puede que ya no aplique.
                    if ($item instanceof SalesQuoteItem && ($item->discount !== null || $item->price === null || $item->source_price === null || ! Decimal::equals($item->price, $item->source_price))) {
                        $review[] = (string) __('«:name» conserva el precio que le puso tu equipo.', ['name' => $row['name']]);
                    }
                    unset($had[$n]);
                    break;
                }
            }
            $lines[] = $line;
            if ($row['review'] !== null) {
                $review[] = $row['review'];
            }
        }

        return new self(QuoteInput::from(['lines' => $lines] + $base), $currency, $review);
    }

    /**
     * ¿Lleva lo mismo, en las mismas cantidades?
     *
     * @param  list<Row>  $rows
     */
    public static function same(SalesQuote $quote, array $rows): bool
    {
        $want = [];
        foreach ($rows as $row) {
            $want[] = $row['ref'].'='.Decimal::of($row['quantity'], 3);
        }
        $has = array_map(fn (array $l): string => self::refOf($l).'='.Decimal::of((string) $l['quantity'], 3), QuoteInput::of($quote)['lines']);
        sort($want);
        sort($has);

        return $want === $has;
    }

    /**
     * ¿Tienen algo en común? Entonces es la misma con cambios, no otra.
     *
     * @param  array<array-key, mixed>  $lines  los renglones de una y de otra (`QuoteInput`, o lo que devuelve `rows`)
     * @param  array<array-key, mixed>  $others
     */
    public static function share(array $lines, array $others): bool
    {
        $refs = fn (array $of): array => array_map(fn (mixed $l): string => self::refOf((array) $l), $of);

        return array_intersect($refs($lines), $refs($others)) !== [];
    }

    /** @param  array<string, mixed>  $line */
    private static function refOf(array $line): string
    {
        return match (true) {
            is_string($line['product_id'] ?? null) => 'product:'.$line['product_id'],
            is_string($line['service_id'] ?? null) => 'service:'.$line['service_id'],
            default => 'name:'.mb_strtolower(is_string($line['name'] ?? null) ? $line['name'] : ''),
        };
    }

    /**
     * Uno que salió del archivo de la tienda (`$feed`, 0.95.0) no está en vivo: si su precio es de hace días o no se sabe si hay, lo ve el equipo antes.
     *
     * @return Row
     */
    private static function fromCatalog(Product $product, string $quantity, string $currency, Workspace $ws, ?ProductFeed $feed): array
    {
        $name = (string) $product->getAttribute('name');
        $left = $product->getAttribute('stock_qty');
        $stock = (string) $product->getAttribute('stock_status');

        return ['ref' => 'product:'.$product->publicId(), 'name' => mb_substr($name, 0, 200), 'quantity' => $quantity, 'price' => QuoteLines::price($product, $currency), 'source' => 'catalog',
            'product_id' => $product->publicId(), 'service_id' => null, 'review' => match (true) {
                $stock === 'outofstock' => (string) __('«:name» está agotado en tu tienda.', ['name' => $name]),
                $stock !== 'onbackorder' && is_numeric($left) && (float) $left < (float) $quantity => (string) __('De «:name» quedan :left y pide :quantity.', ['name' => $name,
                    'left' => QuoteTexts::quantity(Decimal::of((string) max(0, (float) $left), 3), null), 'quantity' => QuoteTexts::quantity($quantity, null)]),
                $feed !== null && FeedAge::unsure($feed->data_at) => (string) __('El precio de «:name» es del catálogo :from y puede haber cambiado.', ['name' => $name, 'from' => FeedDate::from($feed->data_at, $ws)]),
                $feed !== null && $product->getAttribute('stock_status') === null => (string) __('El catálogo no dice si hay «:name».', ['name' => $name]),
                default => null,
            }];
    }

    /**
     * Los productos que pide, por su ID en la tienda, y las opciones de los que las tienen y todavía no eligió.
     *
     * @param  list<array<string, mixed>>  $wants
     * @return array{0: Collection<string, Product>, 1: Collection<string, Collection<int, Product>>}
     */
    private static function catalog(?Site $site, array $wants): array
    {
        $ids = array_values(array_unique(array_filter([...array_map(fn (array $w): string => self::text($w['product_id'] ?? null, self::CODE), $wants), ...array_map(fn (array $w): string => self::text($w['variation_id'] ?? null, self::CODE), $wants)])));
        if ($site === null || $ids === []) {
            return [new Collection, new Collection];
        }
        $base = fn () => Product::query()->where('site_id', $site->id)->whereNull('deleted_at')->where('status', 'publish');
        /** @var Collection<string, Product> $products */
        $products = $base()->whereIn('external_id', $ids)->get()->keyBy(fn (Product $p): string => (string) $p->external_id)->toBase();
        /** @var Collection<string, Collection<int, Product>> $options */
        $options = $base()->whereIn('parent_external_id', $products->keys()->all())->orderBy('id')->get()->toBase()->groupBy(fn (Product $p): string => (string) $p->getAttribute('parent_external_id'));
        // Uno con opciones que todavía no han llegado del catálogo: no se sabe cuánto vale la que quiere.
        foreach ($products as $p) {
            if ($p->getAttribute('type') === 'variable' && ! $options->has((string) $p->external_id)) {
                $p->setAttribute('price', null);
            }
        }

        return [$products, $options];
    }

    /**
     * @param  Collection<int, Product>  $options
     * @return list<array<string, mixed>>
     */
    private static function options(Product $product, Collection $options, string $currency): array
    {
        $prefix = '/^'.preg_quote((string) $product->getAttribute('name'), '/').'\s*[-–—:]?\s*/iu';

        return array_values($options->take(self::MAX_OPTIONS)->map(fn (Product $o): array => ['variation_id' => (string) $o->external_id,
            'name' => trim((string) preg_replace($prefix, '', (string) $o->getAttribute('name'))) ?: (string) $o->getAttribute('name'),
            'price' => ($price = QuoteLines::price($o, $currency)) !== null ? QuoteTexts::price($price, $currency) : null,
            'available' => $o->getAttribute('product_feed_id') !== null && $o->getAttribute('stock_status') === null ? 'sin dato' : $o->getAttribute('stock_status') !== 'outofstock'])->all());
    }

    /** «2», «2.5» o 2.5; null si no se sabe cuánto. */
    private static function quantity(mixed $value): ?string
    {
        $value = is_string($value) ? str_replace(',', '.', trim($value)) : $value;
        $quantity = is_numeric($value) ? round((float) $value, 3) : 0.0;

        return $quantity > 0 && $quantity <= (float) QuoteLine::MAX_QUANTITY ? Decimal::of((string) $quantity, 3) : null;
    }

    private static function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? UntrustedText::line((string) $value, $max) : '';
    }

    /**
     * @param  array<string, mixed>  $which
     * @return array{0: list<Row>, 1: array<string, mixed>}
     */
    private static function missing(string $note, array $which = []): array
    {
        return [[], ['ok' => false] + $which + ['note' => $note]];
    }
}
