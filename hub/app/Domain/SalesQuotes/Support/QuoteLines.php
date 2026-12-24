<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Models\Product;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteItem;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Guarda los renglones de una cotización (0.92.0): los que siguen conservan su código, para poder decir qué cambió; los que ya no están,
 * se borran. Corre dentro de la transacción de `QuoteDesk`.
 *
 * Cuánto vale hoy en el catálogo o en la agenda (`source_price`) lo lee el hub, nunca llega de afuera. Se vuelve a leer solo si el
 * renglón es nuevo, cambió de producto o le cambiaron el precio: así «tu catálogo cambió desde entonces» sale cuando cambió el catálogo.
 *
 * @phpstan-import-type Line from QuoteInput
 */
final class QuoteLines
{
    /** @param list<Line> $lines */
    public static function save(SalesQuote $quote, array $lines): void
    {
        $have = $quote->items()->get()->keyBy(fn (SalesQuoteItem $i): string => $i->publicId());
        $products = self::sources(Product::class, Product::ID_PREFIX, array_column($lines, 'product_id'));
        $services = self::sources(BookingService::class, BookingService::ID_PREFIX, array_column($lines, 'service_id'));
        $kept = [];
        foreach ($lines as $n => $line) {
            $item = $line['id'] !== null && ! isset($kept[$line['id']]) ? $have->get($line['id']) : null;
            $item ??= new SalesQuoteItem(['workspace_id' => $quote->workspace_id, 'quote_id' => $quote->id]);
            $product = $line['product_id'] !== null ? $products->get(self::plain(Product::ID_PREFIX, $line['product_id'])) : null;
            $service = $product === null && $line['service_id'] !== null ? $services->get(self::plain(BookingService::ID_PREFIX, $line['service_id'])) : null;
            // Uno que ya no está en el catálogo sigue diciendo de dónde salió, si ya era de esta cotización.
            [$productId, $serviceId] = [$product?->getKey() ?? self::still($item, 'product_id', Product::ID_PREFIX, $line['product_id']),
                $service?->getKey() ?? self::still($item, 'booking_service_id', BookingService::ID_PREFIX, $line['service_id'])];
            $fresh = ! $item->exists || $item->product_id !== $productId || $item->booking_service_id !== $serviceId || $item->price !== $line['price'];
            $item->fill([
                'position' => $n, 'name' => $line['name'], 'detail' => $line['detail'], 'unit' => $line['unit'], 'quantity' => $line['quantity'], 'price' => $line['price'],
                'discount_type' => $line['discount_type'], 'discount' => $line['discount'], 'tax_rate' => $line['tax_rate'], 'optional' => $line['optional'], 'chosen' => $line['chosen'],
                'source' => match (true) {
                    $productId !== null => 'catalog', $serviceId !== null => 'service', $line['source'] === 'ai' => 'ai', default => 'hand'
                },
                'product_id' => $productId, 'booking_service_id' => $serviceId,
            ]);
            if ($fresh) {
                $item->source_price = self::price($product ?? $service, $quote->currency);
            }
            $item->save();
            $kept[$item->publicId()] = true;
        }
        $quote->items()->whereNotIn('id', array_map(fn (string $id): string => self::plain(SalesQuoteItem::ID_PREFIX, $id), array_keys($kept)))->delete();
        $quote->load('items');
    }

    /**
     * Cuánto vale hoy, para proponerlo o comparar. Null si no tiene precio (el catálogo lo guarda en cero) o está en otra moneda: ese lo
     * escribe una persona.
     */
    public static function price(Product|BookingService|null $from, string $currency): ?string
    {
        $price = $from?->getAttribute('price');
        if ($from === null || ! is_numeric($price) || (float) $price <= 0) {
            return null;
        }
        // Los servicios, y los productos que no la dicen, están en la moneda del negocio: la de una cotización vieja puede ser otra.
        $own = ($from instanceof Product ? $from->getAttribute('currency') : null) ?? (app(CurrentWorkspace::class)->get()->currency ?: 'COP');

        return strtoupper((string) $own) === strtoupper($currency) ? Decimal::of((string) $price) : null;
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @param  list<string|null>  $ids
     * @return Collection<array-key, T>
     */
    private static function sources(string $model, string $prefix, array $ids): Collection
    {
        $ids = array_values(array_unique(array_map(fn (string $id): string => self::plain($prefix, $id), array_filter($ids, is_string(...)))));

        return $ids !== [] ? $model::query()->whereIn('id', $ids)->get()->keyBy('id') : new Collection;
    }

    private static function still(SalesQuoteItem $item, string $column, string $prefix, ?string $id): ?string
    {
        $was = $item->getAttribute($column);

        return $id !== null && is_string($was) && $was === self::plain($prefix, $id) ? $was : null;
    }

    private static function plain(string $prefix, string $id): string
    {
        return PrefixedId::decode($prefix, $id) ?? '';
    }
}
