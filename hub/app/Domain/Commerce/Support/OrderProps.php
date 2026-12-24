<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderItem;
use Illuminate\Support\Collection;

/**
 * Lo que se dice de un pedido guardado, con la forma del `order` de los eventos (docs/eventos.md §5): lo lleva una automatización «Cuando algo
 * no pasa» (0.93.0), que empieza sin que la tienda mande nada. Así sirven los mismos mensajes y las mismas condiciones de «Pagó un pedido».
 */
final class OrderProps
{
    /**
     * @param  Collection<int, Order>  $orders
     * @return array<string, array{order: array<string, mixed>}> por el id del pedido
     */
    public static function of(Collection $orders): array
    {
        $items = OrderItem::query()->whereIn('order_id', $orders->pluck('id')->all())->orderBy('id')->get()->groupBy('order_id');
        $out = [];
        foreach ($orders as $o) {
            $out[$o->id] = ['order' => [
                'order_id' => $o->external_id,
                'number' => $o->number ?? $o->external_id,
                'status' => $o->status,
                'created_at' => $o->created_at?->toIso8601ZuluString(),
                'paid_at' => $o->paid_at?->toIso8601ZuluString(),
                'currency' => $o->currency,
                'totals' => ['subtotal' => $o->subtotal, 'discount' => $o->discount, 'shipping' => $o->shipping, 'tax' => $o->tax, 'total' => $o->total, 'refunded' => $o->refunded],
                'payment_method' => ['id' => (string) $o->payment_method_id, 'title' => (string) $o->payment_method_title, 'is_offline' => $o->is_offline_payment],
                'coupons' => $o->coupon_codes ?? [],
                'billing' => array_filter(['city' => $o->shipping_city, 'state' => $o->shipping_region_code, 'country' => $o->shipping_country]),
                'items' => ($items->get($o->id) ?? collect())->map(fn (OrderItem $i): array => ['item_id' => (string) $i->external_item_id, 'product_id' => $i->external_product_id, 'variation_id' => $i->external_variation_id,
                    'sku' => $i->sku, 'name' => $i->name, 'category_ids' => $i->category_ids ?? [], 'brand' => $i->brand, 'qty' => (float) $i->qty, 'unit_price' => $i->unit_price, 'line_total' => $i->line_total])->all(),
            ]];
        }

        return $out;
    }
}
