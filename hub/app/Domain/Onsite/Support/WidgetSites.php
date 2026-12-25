<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Support;

use App\Domain\Commerce\Support\CouponStore;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCapabilities;

/**
 * En qué webs puede salir cada widget (0.95.0, docs/diseno/en-cualquier-web.md §3 y §5): lo que en una web no funciona no se le manda
 * (`PublicWidgetConfig::live`), y el editor lo dice antes de publicar. Con nuestro plugin manda su versión, como siempre: lo que ya salía en
 * un WordPress sigue saliendo.
 */
final class WidgetSites
{
    /** Lo que necesita de la web cada tipo que no sale en todas. */
    public const NEEDS = [
        'store_bar' => SiteCapabilities::ORDERS, 'sticky_buy' => SiteCapabilities::ORDERS, 'cart_suggest' => SiteCapabilities::ORDERS, 'popularity' => SiteCapabilities::ORDERS,
        'referral_welcome' => SiteCapabilities::LOYALTY,
    ];

    public static function shows(Site $site, OnsiteWidget $widget): bool
    {
        if ($site->can(SiteCapabilities::COMMANDS)) {
            return ! match (true) {
                // Chat de la web (0.21.0, docs/diseno/chat-web.md §3.5): su paquete llega con el plugin 0.1.6; con uno anterior no se publica.
                $widget->kind === 'web_chat' => PluginRelease::behind($site, PluginRelease::WEB_CHAT_MIN),
                // Conversión en la tienda (0.55.0): su paquete (`igr-w-store.js`) llega con el plugin 0.1.18.
                in_array($widget->kind, OnsiteWidget::CONVERSION_KINDS, true) => PluginRelease::behind($site, PluginRelease::CONVERSION_WIDGETS),
                default => false,
            };
        }

        return $site->can(self::NEEDS[$widget->kind] ?? SiteCapabilities::WIDGETS)
            // Un formulario que promete un cupón solo sale donde alguien lo puede crear.
            && (! WidgetSchema::givesCoupon($widget) || CouponStore::for($site) !== null);
    }

    /** ¿Promete un cupón que en ninguna de sus webs se puede crear? Sin una web conectada todavía no se sabe. */
    public static function promisesInVain(OnsiteWidget $widget): bool
    {
        if (! WidgetSchema::givesCoupon($widget)) {
            return false;
        }
        $sites = Site::withoutWorkspaceScope()->where('workspace_id', $widget->workspace_id)->answering()->when($widget->site_id !== null, fn ($q) => $q->whereKey($widget->site_id))->get();

        return $sites->isNotEmpty() && $sites->every(fn (Site $s) => CouponStore::for($s) === null);
    }
}
