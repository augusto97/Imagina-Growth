<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Inbound;

use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;

/**
 * Un entrante tal como se guardó (0.84.0), para terminar los pasos que quedaron a mitad: con la opción numerada ya traducida, el
 * formulario ya leído y el anuncio del que llegó, que solo se conocían la primera vez.
 */
final class StoredInbound
{
    public static function of(Message $message): InboundMessage
    {
        $p = (array) $message->payload;
        $text = self::string($p['text'] ?? null);
        $media = is_array($p['media'] ?? null) ? $p['media'] : [];
        // En WhatsApp oficial lo que acompaña a un archivo es el pie, que no cuenta como palabra de baja ni como código del sitio.
        $caption = $media !== [] && $message->provider === 'meta_cloud';

        return new InboundMessage(
            from: '',
            providerMessageId: (string) $message->provider_message_id,
            type: self::string($p['type'] ?? null) ?? 'text',
            at: CarbonImmutable::instance($message->queued_at ?? $message->created_at ?? now()),
            text: $caption ? null : $text,
            buttonPayload: self::string($p['button_payload'] ?? null),
            contextMessageId: self::string($p['context_id'] ?? null),
            ctwaClid: self::string($p['ctwa_clid'] ?? null),
            referralSourceType: self::string($p['referral_source'] ?? null),
            referralSourceId: self::string($p['referral_id'] ?? null),
            mediaId: self::string($media['id'] ?? null),
            mediaMime: self::string($media['mime'] ?? null),
            caption: $caption ? $text : null,
            mediaUrl: self::string($media['url'] ?? null),
            standby: ($p['standby'] ?? false) === true,
            contextFrom: self::string($p['context_from'] ?? null),
        );
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
