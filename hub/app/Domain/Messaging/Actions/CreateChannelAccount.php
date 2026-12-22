<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;

/**
 * Crea la cuenta de un canal en el espacio de trabajo actual (Configuración → Conexiones) y, si queda activa y el canal
 * no tiene otra por defecto, la deja por defecto (nunca una conexión no oficial). La usan `ChannelController` y, desde
 * la 0.58.0, `SmsChannelController` (Infobip y BulkGate).
 */
final class CreateChannelAccount
{
    /** @param array<string, mixed> $config los datos cifrados de la cuenta (claves, remitente…) */
    public function handle(string $workspaceId, Channel $channel, string $provider, string $name, array $config, ?string $externalId, ?string $identity, string $status): ChannelAccount
    {
        $account = ChannelAccount::query()->create([
            'workspace_id' => $workspaceId,
            'channel' => $channel,
            'provider' => $provider,
            'display_name' => mb_substr($name, 0, 120),
            'config' => $config,
            'external_id' => $externalId,
            'identity' => $identity,
            'status' => $status,
            'is_default' => false,
        ]);
        if ($status === 'active') {
            $this->ensureDefault($account);
        }

        return $account;
    }

    /** Si el canal no tiene otra cuenta activa por defecto, esta queda por defecto (las no oficiales nunca). */
    public function ensureDefault(ChannelAccount $account): void
    {
        $hasDefault = ChannelAccount::query()->where('channel', $account->channel->value)->where('is_default', true)->whereIn('status', ChannelAccount::CONNECTED)->whereKeyNot($account->id)->exists();
        if (! $hasDefault && ! $account->isUnofficial()) {
            $account->forceFill(['is_default' => true])->save();
        }
    }
}
