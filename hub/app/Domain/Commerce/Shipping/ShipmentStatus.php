<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Shipping;

/**
 * **La** regla de los estados de un envío (0.49.0): el orden, qué se avisa al cliente y cómo se dicen. `in_transit` se
 * avisa como «despachado» (es la primera vez que el paquete sale) y `exception` («con novedad») se avisa una vez. Un
 * envío entregado solo puede pasar a devuelto; uno devuelto o cancelado no cambia.
 */
final class ShipmentStatus
{
    public const STATUSES = ['created', 'shipped', 'in_transit', 'out_for_delivery', 'delivered', 'exception', 'returned', 'canceled'];

    /** Los estados que se avisan (el disparador del flujo 37). */
    public const NOTIFY = ['shipped', 'out_for_delivery', 'delivered', 'exception'];

    /** El avance de un envío que va bien. */
    private const RANK = ['created' => 0, 'shipped' => 1, 'in_transit' => 2, 'out_for_delivery' => 3, 'delivered' => 4];

    /** ¿Es un estado nuestro? */
    public static function valid(string $status): bool
    {
        return in_array($status, self::STATUSES, true);
    }

    /** Lo que se avisa al llegar a `$status`, o null si no se avisa. */
    public static function notifyAs(string $status): ?string
    {
        if ($status === 'in_transit') {
            return 'shipped';
        }

        return in_array($status, self::NOTIFY, true) ? $status : null;
    }

    /** ¿Se acepta pasar de `$from` a `$to`? El mismo estado sí (puede cambiar el detalle o la ubicación). */
    public static function accepts(string $from, string $to): bool
    {
        if (! self::valid($to) || in_array($from, ['returned', 'canceled'], true)) {
            return $from === $to;
        }
        if ($from === 'delivered') {
            return in_array($to, ['delivered', 'returned'], true);
        }
        if ($from === 'exception' || in_array($to, ['exception', 'returned', 'canceled'], true)) {
            return true;
        }

        return (self::RANK[$to] ?? 0) >= (self::RANK[$from] ?? 0);
    }

    /** En qué paso va de los 4 de la página del envío (guía, en camino, en reparto, entregado); null si se devolvió o canceló. */
    public static function progress(string $status): ?int
    {
        return match ($status) {
            'created' => 1,
            'shipped', 'in_transit', 'exception' => 2,
            'out_for_delivery' => 3,
            'delivered' => 4,
            default => null,
        };
    }

    /** El estado en palabras para el cliente y la bandeja. */
    public static function words(string $status): string
    {
        return match ($status) {
            'created' => __('Guía creada'),
            'shipped' => __('Despachado'),
            'in_transit' => __('En camino'),
            'out_for_delivery' => __('En reparto'),
            'delivered' => __('Entregado'),
            'exception' => __('Con novedad'),
            'returned' => __('Devuelto'),
            'canceled' => __('Envío cancelado'),
            default => $status,
        };
    }
}
