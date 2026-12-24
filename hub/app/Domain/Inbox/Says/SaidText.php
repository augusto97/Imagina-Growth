<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;

/**
 * Lo que dijo la persona en un mensaje, para «Si el cliente dice…» (0.93.0): lo que escribió, lo que dijo en la nota de voz y lo que se lee en
 * la foto o el PDF que mandó. Es el mismo texto para preguntarle a la IA, para buscar la cita y para mostrarla marcada.
 */
final class SaidText
{
    public static function of(Message $message): string
    {
        $payload = (array) $message->payload;
        // Un botón o una opción son palabras del negocio, no de la persona. Y un chat al que la IA no le contesta tampoco se lee.
        if (($payload['button_payload'] ?? null) !== null || ($payload['option_reply'] ?? null) !== null || ($payload['no_ai'] ?? false) === true) {
            return '';
        }
        $text = is_string($payload['text'] ?? null) ? trim($payload['text']) : '';
        $heard = SharedContent::heard($payload);
        if ($heard !== null) {
            // El proveedor que ya la trae transcrita la pone también como texto.
            return $text === '' || $text === $heard ? $heard : $text."\n".$heard;
        }
        $seen = SharedContent::understood($payload);

        return trim($text.($seen !== null ? "\n".trim(UntrustedText::safe($seen)) : ''));
    }

    /** Con qué se mandó, para mostrarlo: una nota de voz (`audio`), una foto o un archivo (`image`) o nada. */
    public static function kind(Message $message): ?string
    {
        $payload = (array) $message->payload;

        return match (true) {
            SharedContent::heard($payload) !== null => 'audio',
            SharedContent::understood($payload) !== null => 'image',
            default => null,
        };
    }

    /** ¿Falta escuchar la nota de voz o ver la foto? */
    public static function waiting(Message $message): bool
    {
        return MediaUnderstanding::pending($message);
    }
}
