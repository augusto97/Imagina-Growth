<?php

declare(strict_types=1);

namespace App\Domain\Sites\Support;

use App\Domain\Sites\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Qué puede cada web (0.95.0, docs/diseno/en-cualquier-web.md §3 y §5). Es la única regla: las pantallas, las estrategias, los requisitos, las
 * herramientas del agente y los comandos le preguntan a ella, y nadie más mira `platform` ni `install`. `Site::can()` para una web que ya se
 * tiene; `Site::whereCan()` para buscarlas; `only()` para una consulta sin modelo.
 *
 * Una web entra de dos formas. Con el plugin de WordPress (`plugin`) manda sus datos firmados y recibe comandos. Con la línea de código
 * (`script`) solo vive en el navegador de cada persona: nada va firmado, así que nada de lo que llega por ahí se cree como una venta ni como
 * un dato de un cliente. Por eso manda cómo se conectó y no con qué está hecha: WooCommerce con la línea no tiene pedidos.
 */
final class SiteCapabilities
{
    public const PLUGIN = 'plugin';

    public const SCRIPT = 'script';

    /** El chat con el agente, el botón de WhatsApp, los formularios, los popups, el quiz, la calculadora y el botón de la agenda. */
    public const WIDGETS = 'widgets';

    /** Páginas vistas, campañas y clics. */
    public const VISITS = 'visits';

    /** Los productos salen del archivo que la tienda ya le manda a Google. */
    public const PRODUCT_FEED = 'product_feed';

    /** Pedidos, carritos y su recuperación, suscripciones y la importación del historial. */
    public const ORDERS = 'orders';

    /** Cupones que crea la app. */
    public const COUPONS = 'coupons';

    /** Puntos, saldo a favor y referidos en la tienda. */
    public const LOYALTY = 'loyalty';

    /** Lo que se ve en la ficha del producto: reseñas, preguntas y recomendados. */
    public const PRODUCT_PAGE = 'product_page';

    /** Avisos del navegador. */
    public const PUSH = 'push';

    /** «Avísame cuando llegue». */
    public const RESTOCK = 'restock';

    /** Existencias al momento y estado de un pedido, preguntándole a la tienda. */
    public const LIVE_STOCK = 'live_stock';

    /** Lo que la persona llena en los formularios que la web ya tenía. */
    public const OWN_FORMS = 'own_forms';

    /** Comandos firmados, la versión del plugin y cómo está por dentro. */
    public const COMMANDS = 'commands';

    public const ALL = [
        self::WIDGETS, self::VISITS, self::PRODUCT_FEED, self::ORDERS, self::COUPONS, self::LOYALTY, self::PRODUCT_PAGE, self::PUSH, self::RESTOCK,
        self::LIVE_STOCK, self::OWN_FORMS, self::COMMANDS,
    ];

    /** Las que se conectan con la línea de código. `other`: una a la medida o una que no reconocimos. */
    public const SCRIPT_PLATFORMS = ['shopify', 'tiendanube', 'wix', 'webflow', 'squarespace', 'other'];

    /** Las que son una tienda, aunque sus pedidos no nos lleguen. */
    private const SHOPS = ['woocommerce', 'shopify', 'tiendanube'];

    private const BY_SCRIPT = [self::WIDGETS, self::VISITS, self::PRODUCT_FEED];

    private const BY_WORDPRESS = [self::WIDGETS, self::VISITS, self::PRODUCT_FEED, self::OWN_FORMS, self::COMMANDS];

    private const BY_WOOCOMMERCE = [
        self::WIDGETS, self::VISITS, self::ORDERS, self::COUPONS, self::LOYALTY, self::PRODUCT_PAGE, self::PUSH, self::RESTOCK, self::LIVE_STOCK, self::OWN_FORMS, self::COMMANDS,
    ];

    /** @return list<string> */
    public static function of(Site $site): array
    {
        return self::from($site->install, $site->platform);
    }

    /** @return list<string> lo mismo, con lo que se leyó de la base sin el modelo */
    public static function from(string $install, string $platform): array
    {
        return match (true) {
            $install === self::SCRIPT => self::BY_SCRIPT,
            $platform === 'woocommerce' => self::BY_WOOCOMMERCE,
            default => self::BY_WORDPRESS,
        };
    }

    public static function can(Site $site, string $what): bool
    {
        return in_array($what, self::of($site), true);
    }

    /**
     * Deja en la consulta solo las webs que pueden eso.
     *
     * @param  Builder<Site>|QueryBuilder  $query
     */
    public static function only(Builder|QueryBuilder $query, string $what, string $table = 'sites'): void
    {
        $query->where(function (Builder|QueryBuilder $q) use ($what, $table): void {
            $plugin = array_keys(array_filter(['woocommerce' => self::BY_WOOCOMMERCE, 'wordpress' => self::BY_WORDPRESS], fn (array $can): bool => in_array($what, $can, true)));
            $q->where(fn (Builder|QueryBuilder $q) => $q->where($table.'.install', self::PLUGIN)->whereIn($table.'.platform', $plugin));
            if (in_array($what, self::BY_SCRIPT, true)) {
                $q->orWhere($table.'.install', self::SCRIPT);
            }
        });
    }

    /**
     * Deja en la consulta solo las que son una tienda, aunque sus pedidos no nos lleguen.
     *
     * @param  Builder<Site>|QueryBuilder  $query
     */
    public static function onlyShops(Builder|QueryBuilder $query, string $table = 'sites'): void
    {
        $query->whereIn($table.'.platform', self::SHOPS);
    }

    /**
     * Las tiendas primero, y entre ellas la que nos manda sus pedidos (`Site::storeFirst`).
     *
     * @param  Builder<Site>|QueryBuilder  $query
     */
    public static function storeFirst(Builder|QueryBuilder $query): void
    {
        $query->orderByRaw('case when install = ? and platform = ? then 0 when platform in (?, ?, ?) then 1 else 2 end', [self::PLUGIN, 'woocommerce', ...self::SHOPS]);
    }

    /** ¿Vende productos? Para hablarle de productos y no de servicios; lo que se puede hacer con sus pedidos lo dice `ORDERS`. */
    public static function sells(Site $site): bool
    {
        return self::isShop($site->platform);
    }

    /** Lo mismo, antes de conectarla (0.95.0): cuando solo se sabe con qué está hecha. */
    public static function isShop(string $platform): bool
    {
        return in_array($platform, self::SHOPS, true);
    }

    /** ¿Se conectó con la línea de código y no con nuestro plugin? Para decir qué hay que hacer; lo que puede lo dice `can`. */
    public static function byLine(string $install): bool
    {
        return $install === self::SCRIPT;
    }

    /** `source.platform` de los eventos de esa web (eventos.md §2). */
    public static function source(Site $site): string
    {
        return match (true) {
            $site->install === self::SCRIPT => 'web',
            $site->platform === 'woocommerce' => 'woocommerce',
            default => 'wordpress',
        };
    }
}
