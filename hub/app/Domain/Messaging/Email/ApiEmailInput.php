<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

/**
 * Lo que pega el cliente al conectar su correo por API (`POST channels/email/api`), ya validado en forma. Nunca va a un
 * log: lleva la clave.
 */
final class ApiEmailInput
{
    public function __construct(
        public readonly string $provider,
        public readonly string $apiKey,
        public readonly string $fromEmail,
        public readonly string $fromName,
        public readonly ?string $replyTo = null,
        public readonly ?string $region = null,          // Mailgun y SendGrid: us | eu
        public readonly ?string $signingKey = null,      // Mailgun: HTTP webhook signing key
        public readonly ?string $webhookSecret = null,   // Resend: el «Signing secret» de un webhook creado a mano
        public readonly ?string $marketingStream = null, // Postmark: el stream de Broadcast para el marketing
        public readonly ?string $sendingDomain = null,   // Mailgun: el dominio de envío si es un subdominio (mg.tienda.co)
    ) {}

    public function domain(): string
    {
        return strtolower(substr((string) strrchr($this->fromEmail, '@'), 1));
    }
}
