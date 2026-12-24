<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

/**
 * Las cifras que cada negocio decide (0.94.0, docs/diseno/para-la-agencia.md §2): cuánto descuenta un cupón, cuántos puntos o cuánto saldo
 * se regala, desde qué compra el envío es gratis y en qué horario. Nunca viajan: una pieza nueva llega sin valor y se pide, y en una que ya
 * estaba se queda el de ese cliente.
 */
final class OwnAmounts
{
    /** En un paso «Cupón» o en el cupón de un popup. La clase de descuento sí viaja: es parte de la idea. */
    public const COUPON = ['amount', 'minimum_amount', 'prefix'];

    /** Los de la barra de la tienda: desde qué compra es gratis el envío, hasta qué hora y qué días despachan. */
    private const CONTENT = ['amount', 'cutoff', 'ship_days'];

    /** Cuándo y dónde sale: las páginas son de su sitio, y el horario y el valor del carrito, de su negocio. */
    private const TARGETING = ['pages', 'hours', 'cart_value_min'];

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function widget(array $item): array
    {
        $item['targeting'] = self::blank((array) ($item['targeting'] ?? []), self::TARGETING);
        $item['content'] = self::content((array) ($item['content'] ?? []));
        foreach ((array) ($item['variants'] ?? []) as $i => $variant) {
            if (is_array($variant) && is_array($variant['content'] ?? null)) {
                $item['variants'][$i]['content'] = self::content($variant['content']);
            }
        }
        $item['coupon_config'] = self::coupon((array) ($item['coupon_config'] ?? []));

        return $item;
    }

    /**
     * @param  array<string, mixed>  $coupon
     * @return array<string, mixed>
     */
    public static function coupon(array $coupon): array
    {
        $out = self::blank($coupon, self::COUPON);
        foreach ((array) ($out['prizes'] ?? []) as $i => $prize) {
            if (is_array($prize) && is_array($prize['coupon'] ?? null)) {
                $out['prizes'][$i]['coupon'] = self::blank($prize['coupon'], self::COUPON);
            }
        }

        return $out;
    }

    /**
     * Esas cifras, sin valor. La clave se queda: quien la lea encuentra que falta, no que no existe.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function blank(array $values, array $keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $values)) {
                $values[$key] = $key === 'prefix' ? '' : null;
            }
        }

        return $values;
    }

    /**
     * Los códigos y los porcentajes de los cupones de una pieza, para quitar también lo que sus textos prometen ({@see OwnData::withDiscounts}).
     *
     * @return array{0: list<string>, 1: list<float|int|string>}
     */
    public static function discounts(mixed $value): array
    {
        $codes = $percents = [];
        $walk = function (mixed $v) use (&$walk, &$codes, &$percents): void {
            if (! is_array($v)) {
                return;
            }
            if (is_string($v['coupon_code'] ?? null)) {
                $codes[] = $v['coupon_code'];
            }
            if (is_numeric($v['amount'] ?? null) && ($v['kind'] ?? 'percent') === 'percent') {
                $percents[] = $v['amount'];
            }
            foreach ($v as $x) {
                $walk($x);
            }
        };
        $walk($value);

        return [$codes, $percents];
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private static function content(array $content): array
    {
        $content = self::blank($content, self::CONTENT);
        if (is_array($content['wa'] ?? null)) {
            $content['wa']['number'] = '';
        }

        return $content;
    }
}
