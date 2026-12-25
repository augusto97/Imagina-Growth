<?php

declare(strict_types=1);

namespace App\Domain\Sites\Support;

use App\Domain\Sites\Models\Site;

/**
 * Lo que puede la web de un negocio, juntando todas las que tiene (0.95.0, docs/diseno/en-cualquier-web.md §3 y §5). Lo usan las pantallas, las
 * estrategias y «Para empezar», que hablan del negocio y no de una web: lo que ninguna puede no aparece, o dice por qué.
 *
 * Null: todavía no se sabe y todo sale como siempre. Pasa sin ninguna web conectada y con un WordPress que tiene nuestro plugin pero no WooCommerce,
 * porque la tienda puede llegar mañana. Con la línea de código no: lo que esa web no puede hoy no lo va a poder.
 */
final class BusinessWebs
{
    /**
     * @param  iterable<Site|\stdClass>  $webs  las que ya contestan (`Site::answers`), con su `install` y su `platform`
     * @return list<string>|null
     */
    public static function together(iterable $webs): ?array
    {
        $can = [];
        $shop = $tomorrow = false;
        foreach ($webs as $web) {
            [$install, $platform] = [(string) $web->install, (string) $web->platform];
            $mine = SiteCapabilities::from($install, $platform);
            $can = [...$can, ...$mine];
            $shop = $shop || SiteCapabilities::isShop($platform);
            $tomorrow = $tomorrow || (in_array(SiteCapabilities::COMMANDS, $mine, true) && ! in_array(SiteCapabilities::ORDERS, $mine, true));
        }

        return $can === [] || ($tomorrow && ! $shop) ? null : array_values(array_intersect(SiteCapabilities::ALL, $can));
    }
}
