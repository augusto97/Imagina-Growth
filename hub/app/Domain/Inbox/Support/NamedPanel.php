<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

/**
 * El panel al lado del chat para quien solo nombraron en él (0.88.0, `ChatAccess`): lo que hace falta para responder (cómo se llama, de
 * dónde es, sus últimos pedidos y su carrito) y nada más de su perfil: ni grupos, ni lead, ni lo que la IA recuerda, ni cobros, puntos
 * o saldo. Va por lista de lo que **sí** sale: lo que se agregue al panel no se le muestra por accidente.
 */
final class NamedPanel
{
    private const CONTACT = ['name', 'phone', 'city', 'orders_count'];

    private const ORDER = ['id', 'number', 'status', 'total', 'currency', 'created_at', 'shipment'];

    private const CART = ['status', 'items_count', 'subtotal', 'currency', 'items'];

    /**
     * @param  array<string, mixed>  $panel  lo que arma `InboxQuery::panel`
     * @return array<string, mixed>
     */
    public static function from(array $panel): array
    {
        if ($panel === []) {
            return [];
        }

        return [
            'guest' => true,
            'contact' => self::only((array) $panel['contact'], self::CONTACT),
            'orders' => array_map(fn ($order): array => self::only((array) $order, self::ORDER), array_values((array) $panel['orders'])),
            'cart' => is_array($panel['cart'] ?? null) ? self::only($panel['cart'], self::CART) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function only(array $values, array $keys): array
    {
        return array_intersect_key($values, array_flip($keys));
    }
}
