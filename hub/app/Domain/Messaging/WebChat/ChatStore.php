<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use App\Domain\Commerce\Models\Product;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;

/**
 * Desde qué web se le vende a quien escribe (0.95.0, docs/diseno/en-cualquier-web.md §5): de ahí salen los productos, los pedidos, los cupones y el
 * enlace para pagar. Por WhatsApp, Messenger o Instagram, la tienda del negocio. En el chat de una web, esa misma; y si es una página que no vende
 * (la de Wix de un negocio que tiene su tienda en WordPress), también la tienda: ahí se compra igual que por WhatsApp.
 */
final class ChatStore
{
    public static function of(string $workspaceId, ?Conversation $conversation): ?Site
    {
        $web = self::web($workspaceId, $conversation);
        if ($web !== null && self::sells($web)) {
            return $web;
        }
        $store = Site::query()->where('workspace_id', $workspaceId)->mainSite()->first();

        return $web === null || ($store !== null && self::sells($store)) ? $store : $web;
    }

    /** La web desde la que escribe, si es el chat de una. */
    public static function web(string $workspaceId, ?Conversation $conversation): ?Site
    {
        $account = $conversation !== null ? ChannelAccount::query()->find($conversation->channel_account_id) : null;

        return $account?->channel !== Channel::Web ? null
            : Site::query()->where('workspace_id', $workspaceId)->whereKey((string) $account->external_id)->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->first();
    }

    /** Es una tienda o, aunque no lo parezca (una hecha a la medida), sus productos llegan de su archivo. */
    private static function sells(Site $site): bool
    {
        return SiteCapabilities::sells($site) || Product::query()->where('site_id', $site->id)->whereNull('deleted_at')->exists();
    }
}
