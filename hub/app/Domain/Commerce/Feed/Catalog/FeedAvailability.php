<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Catalog;

/**
 * Si hay o no, como lo dicen los archivos de Google, Meta y las hojas hechas a mano (0.95.0). Lo que no está en la lista es «sin dato» (null), y sin
 * dato nunca se le dice a un cliente que hay.
 */
final class FeedAvailability
{
    private const KNOWN = [
        'instock' => 'instock', 'instockonline' => 'instock', 'instoreonly' => 'instock', 'onlineonly' => 'instock', 'limitedavailability' => 'instock', 'disponible' => 'instock', 'enstock' => 'instock', 'enexistencia' => 'instock',
        'outofstock' => 'outofstock', 'soldout' => 'outofstock', 'discontinued' => 'outofstock', 'agotado' => 'outofstock', 'sinstock' => 'outofstock', 'sinexistencias' => 'outofstock', 'nodisponible' => 'outofstock',
        'preorder' => 'onbackorder', 'backorder' => 'onbackorder', 'presale' => 'onbackorder', 'availablefororder' => 'onbackorder', 'preventa' => 'onbackorder', 'porencargo' => 'onbackorder', 'bajopedido' => 'onbackorder',
    ];

    public static function of(?string $raw, ?string $qty = null): ?string
    {
        $key = (string) preg_replace('~^https?://schema\.org/|[\s_\-]+~i', '', trim((string) $raw));
        $says = self::KNOWN[strtolower($key)] ?? null;
        if ($says === null && $key === '' && $qty !== null && is_numeric($qty)) {
            return (float) $qty > 0 ? 'instock' : 'outofstock';
        }

        return $says;
    }
}
