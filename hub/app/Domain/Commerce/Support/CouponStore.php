<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;

/**
 * Dónde se crean los cupones de una web (0.95.0, docs/diseno/en-cualquier-web.md §3). En ella misma, si puede; si es una página que no vende (una en
 * Wix, un WordPress sin WooCommerce), en la tienda del negocio: quien deja sus datos ahí compra en la tienda. En una tienda de otra plataforma (Shopify
 * con la línea de código), en ninguna parte: un cupón de otra tienda ahí no sirve. Null: a nadie se le promete uno.
 */
final class CouponStore
{
    public static function for(Site $site): ?Site
    {
        return match (true) {
            $site->can(SiteCapabilities::COUPONS) => $site,
            SiteCapabilities::sells($site) => null,
            default => self::of((string) $site->workspace_id),
        };
    }

    /** La del negocio; la más antigua, si tiene varias. */
    public static function of(string $workspaceId): ?Site
    {
        return Site::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereCan(SiteCapabilities::COUPONS)->mainSite()->first();
    }

    /** ¿Ya conectó su web y ahí nadie los puede crear? Sin nada conectado todavía no se sabe: la tienda puede estar por llegar. */
    public static function missing(string $workspaceId): bool
    {
        return self::of($workspaceId) === null && Site::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->answering()->exists();
    }
}
