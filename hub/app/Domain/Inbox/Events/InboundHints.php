<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Events;

use App\Domain\Messaging\Enums\Channel;
use Illuminate\Support\Str;

/**
 * Pistas sin datos personales de un mensaje entrante (0.42.0, rendimiento): con ellas los oyentes de
 * `InboundMessageReceived` que solo atienden un toque de botón, un «(ref: …)» o una respuesta corta («sí»,
 * «confirmo») deciden sin cargar el espacio de trabajo ni descifrar el mensaje, y sin encolar un trabajo
 * (`shouldQueue()`). Son un superconjunto: si una pista dice que sí, el oyente revisa el mensaje como siempre;
 * si dice que no, el oyente no lo habría usado. Sin pistas (un evento armado a mano) cada oyente revisa todo.
 */
final class InboundHints
{
    /** Hasta cuántas palabras cuenta como respuesta corta (`ActionConfirmationIds::shortAnswer` acepta 4). */
    public const SHORT_WORDS = 4;

    public function __construct(
        public readonly bool $whatsapp,  // llegó por WhatsApp
        public readonly bool $button,    // trae `button_payload` (un toque o una respuesta numerada)
        public readonly bool $ref,       // el texto trae «ref: …» (enlace, QR, token del sitio o widget)
        public readonly bool $short,     // texto de 1 a SHORT_WORDS palabras
    ) {}

    public static function of(Channel $channel, ?string $text, ?string $button): self
    {
        return new self(
            whatsapp: $channel === Channel::WhatsApp,
            button: $button !== null && $button !== '',
            ref: $text !== null && preg_match('/\bref:\s*[A-Za-z0-9]{4,12}\b/i', $text) === 1,
            short: self::short($text),
        );
    }

    /**
     * Palabras de letras y números del texto pasado a ASCII, como lo normalizan `ActionConfirmationIds::shortAnswer`
     * y `AppointmentReply` (en minúsculas antes o después de pasarlo a ASCII: se toma el menor de los dos conteos).
     */
    private static function short(?string $text): bool
    {
        if ($text === null || trim($text) === '') {
            return false;
        }
        $words = min(
            preg_match_all('/[A-Za-z0-9]+/', Str::ascii($text)),
            preg_match_all('/[A-Za-z0-9]+/', Str::ascii(Str::lower($text))),
        );

        return $words >= 1 && $words <= self::SHORT_WORDS;
    }
}
