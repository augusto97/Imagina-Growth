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

    /**
     * El anuncio más reciente desde el que escribió en ese chat (0.80.0), con lo que mostraba. null si no llegó de ninguno en
     * esos días o si el mensaje es anterior a la 0.80.0 (no se guardaba qué decía).
     *
     * @return array{title?: string, body?: string, url?: string, image?: string, video?: true, at: string|null}|null
     */
    public static function shown(string $workspaceId, string $conversationId, int $days = 30): ?array
    {
        $row = DB::table('ad_chat_arrivals')->where('workspace_id', $workspaceId)->where('conversation_id', $conversationId)
            ->where('arrived_at', '>=', now()->subDays($days))->orderByDesc('arrived_at')->first(['message_id', 'arrived_at']);
        $message = $row !== null ? Message::query()->where('workspace_id', $workspaceId)->whereKey($row->message_id)->first() : null;
        $ad = $message !== null ? ((array) $message->payload)['ad'] ?? null : null;

        return is_array($ad) && $ad !== [] ? $ad + ['at' => ($message->queued_at ?? $message->created_at)?->toIso8601String()] : null;
    }

    /**
     * El título de cada anuncio según el mensaje que lo trajo (0.80.0), para nombrarlo cuando Meta no da su nombre.
     *
     * @param  array<int|string, string>  $messageOf  anuncio → ID del mensaje
     * @return array<string, string>
     */
    public static function titles(string $workspaceId, array $messageOf): array
    {
        $out = [];
        foreach (array_chunk($messageOf, 200, true) as $chunk) {
            $messages = Message::query()->where('workspace_id', $workspaceId)->whereIn('id', array_values($chunk))->get(['id', 'payload'])->keyBy('id');
            foreach ($chunk as $ad => $id) {
                $title = ((array) $messages->get($id)?->payload)['ad']['title'] ?? null;
                if (is_string($title) && trim($title) !== '') {
                    $out[(string) $ad] = mb_substr(trim($title), 0, 120);
                }
            }
        }

        return $out;
    }

    private static function channel(Message $message): string
    {
        $channel = $message->getAttribute('channel');

        return $channel instanceof \BackedEnum ? (string) $channel->value : (string) $channel;
    }
}
