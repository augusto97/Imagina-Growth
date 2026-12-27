<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Support;

use App\Domain\Campaigns\Support\CalendarChannel;
use App\Domain\Messaging\Models\ChannelAccount;

/**
 * Por qué canal sale la campaña que propone una recomendación (0.84.0, auditoría 84 R31): el correo si está conectado,
 * que no cobra por mensaje, y si no el WhatsApp que sí manda campañas (`CalendarChannel`). Antes salía siempre por correo,
 * también en un negocio que solo tiene WhatsApp. Se decide al hacer clic, no la noche en que se detectó.
 */
final class CampaignChannel
{
    /** null: el negocio todavía no tiene por dónde enviarla. */
    public static function for(string $workspaceId): ?string
    {
        $email = ChannelAccount::query()->sends()->where('workspace_id', $workspaceId)->where('channel', 'email')->whereIn('status', ChannelAccount::CONNECTED)->exists();

        return $email ? 'email' : CalendarChannel::for($workspaceId)['channel'];
    }

    /**
     * Lo que falta y dónde se arregla.
     *
     * @return array{label: string, to: string}
     */
    public static function connect(): array
    {
        return InsightActions::link(__('Conectar WhatsApp o un correo'), 'conexiones?tarjeta=whatsapp');
    }
}
