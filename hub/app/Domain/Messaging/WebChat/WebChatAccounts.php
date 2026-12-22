<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use App\Domain\Messaging\Channels\Drivers\WebChatDriver;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Sites\Models\Site;
use Illuminate\Support\Facades\Cache;

/**
 * La cuenta del chat de la web de cada sitio (docs/diseno/chat-web.md §3.1): `channel = web`, `provider = web`,
 * `external_id` = el sitio, `identity` = su dominio. Se crea al activar el primer widget `web_chat` del sitio o con el
 * primer mensaje si no existe. No va en Ajustes → Canales: se maneja desde el widget.
 */
final class WebChatAccounts
{
    public static function find(Site $site): ?ChannelAccount
    {
        return ChannelAccount::query()->withoutGlobalScopes()->where('workspace_id', $site->workspace_id)
            ->where('provider', WebChatDriver::PROVIDER)->where('external_id', $site->id)->orderBy('created_at')->first();
    }

    /**
     * La cuenta del sitio: la crea o la reactiva si estaba desconectada. Un candado por sitio evita dos cuentas con el primer
     * mensaje. Un mensaje que llega no quita la pausa (0.75.0): se guarda y nadie contesta solo; `$on` (prender el chat) sí.
     */
    public static function forSite(Site $site, bool $on = false): ChannelAccount
    {
        $existing = self::find($site);
        if ($existing !== null && ($existing->isActive() || (! $on && $existing->receives()))) {
            return $existing;
        }

        return Cache::lock('igr-webchat:account:'.$site->id, 10)->block(5, function () use ($site): ChannelAccount {
            $account = self::find($site);
            $attributes = [
                // El nombre de la cuenta es el sitio: la bandeja ya dice el canal («Chat de la web · tienda.co»).
                'display_name' => mb_substr((string) ($site->host ?: $site->name), 0, 120),
                'identity' => mb_substr((string) ($site->host ?: $site->name), 0, 190),
                'status' => 'active',
                'last_error' => null,
            ];
            if ($account !== null) {
                $account->forceFill($attributes)->save();

                return $account;
            }
            $account = new ChannelAccount;
            $account->forceFill($attributes + [
                'workspace_id' => $site->workspace_id,
                'channel' => Channel::Web,
                'provider' => WebChatDriver::PROVIDER,
                'external_id' => $site->id,
                'is_default' => false,
            ])->save();

            return $account;
        });
    }
}
