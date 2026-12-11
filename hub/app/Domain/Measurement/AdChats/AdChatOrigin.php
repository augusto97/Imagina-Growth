<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdChats;

use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Facades\DB;

/**
 * **La** regla de si un entrante llegó de un anuncio (0.29.0, R4) y su registro en `ad_chat_arrivals`. Un clic a
 * WhatsApp trae `ctwa_clid`; Messenger e Instagram, el `referral` (una respuesta a una historia no es un anuncio). Todos
 * son anuncios de Meta. Es la misma regla de la bandeja («Llegó de un anuncio», `InboxQuery`) y de los procedimientos
 * (`AgentConditions::cameFromAd`).
 */
final class AdChatOrigin
{
    public const CHANNELS = ['whatsapp', 'messenger', 'instagram'];

    /** @param  array<string, mixed>  $payload  el `payload` (descifrado) del mensaje */
    public static function isFromAd(array $payload): bool
    {
        return isset($payload['ctwa_clid']) || (isset($payload['referral_source']) && $payload['referral_source'] !== 'story');
    }

    /** Deja la fila del chat que llegó de un anuncio; idempotente por mensaje. Devuelve si la dejó. */
    public static function record(Message $message): bool
    {
        $payload = (array) ($message->payload ?? []);
        $channel = self::channel($message);
        if ($message->direction !== 'in' || ! in_array($channel, self::CHANNELS, true) || ! self::isFromAd($payload)) {
            return false;
        }
        $adId = isset($payload['referral_id']) && is_scalar($payload['referral_id']) ? mb_substr(trim((string) $payload['referral_id']), 0, 60) : '';
        $source = isset($payload['referral_source']) && is_scalar($payload['referral_source']) ? mb_substr((string) $payload['referral_source'], 0, 20) : null;

        return DB::table('ad_chat_arrivals')->insertOrIgnore([
            'workspace_id' => $message->workspace_id,
            'contact_id' => $message->contact_id,
            'conversation_id' => $message->conversation_id,
            'message_id' => $message->id,
            'channel' => $channel,
            'platform' => 'meta',
            'source_type' => $source,
            'ad_id' => $adId !== '' ? $adId : null,
            'has_click_id' => isset($payload['ctwa_clid']),
            'arrived_at' => $message->queued_at ?? $message->created_at ?? now(),
        ]) > 0;
    }

    private static function channel(Message $message): string
    {
        $channel = $message->getAttribute('channel');

        return $channel instanceof \BackedEnum ? (string) $channel->value : (string) $channel;
    }
}
