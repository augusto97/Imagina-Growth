<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Data;

use Carbon\CarbonImmutable;

/**
 * Datos que deja una persona en el sitio: popup, formulario, quiz, «avísame»,
 * reseña o regalo de referido. `consents` son las casillas que marcó por canal
 * (`email`, `whatsapp`, `sms`); `source` queda como origen del consentimiento
 * (`widget:wg_…`, `watch:88`, `review:rv_…`).
 */
final class CaptureInput
{
    /**
     * @param  array<string, bool>  $consents
     * @param  array<string, mixed>  $evidence  se suma a la prueba de cada consentimiento (copia del formulario, texto mostrado, anuncio)
     */
    public function __construct(
        public readonly string $source,
        public readonly ?string $email = null,
        public readonly ?string $phone = null,
        public readonly ?string $firstName = null,
        public readonly ?string $lastName = null,
        public readonly ?string $anonymousId = null,
        public readonly array $consents = [],
        public readonly ?string $pageUrl = null,
        public readonly ?string $ip = null,
        public readonly ?string $userAgent = null,
        public readonly bool $doubleOptInEmail = false,
        public readonly ?string $country = null,
        public readonly array $evidence = [],
        // 0.67.0 (B1, B11): false = lo escribió cualquiera en una página pública (widget, chat, reservas, cotizador,
        // captura): no se apropia de un contacto que ya existe ni reactiva una baja (CaptureContact, IdentityResolver).
        // true solo para lo que llega firmado o lo carga el equipo (leads de anuncios, Imagina Base, el panel).
        public readonly bool $verified = false,
        public readonly ?CarbonImmutable $at = null, // cuándo pasó, si fue antes (0.80.0: un lead de anuncios recuperado)
    ) {}
}
