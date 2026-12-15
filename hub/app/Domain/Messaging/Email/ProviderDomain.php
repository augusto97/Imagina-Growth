<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

/**
 * Lo que dice el proveedor del dominio del remitente (0.58.0): `verified` true o false según su API, o null si su API no
 * deja revisarlo con esa clave (Postmark con el token del servidor, Resend con una clave solo de envío): entonces la
 * cuenta se activa con el DMARC y la prueba de envío. `message` son los pasos en palabras, cortos.
 */
final class ProviderDomain
{
    public function __construct(
        public readonly ?bool $verified,
        public readonly ?string $message = null,
    ) {}

    public static function verified(): self
    {
        return new self(true);
    }

    public static function pending(string $message): self
    {
        return new self(false, $message);
    }

    public static function unknown(string $message): self
    {
        return new self(null, $message);
    }

    /** ¿Deja activar la cuenta? Sí si está verificado o si no se puede saber. */
    public function allows(): bool
    {
        return $this->verified !== false;
    }

    /** @return array{verified: bool|null, message: string|null} */
    public function toArray(): array
    {
        return ['verified' => $this->verified, 'message' => $this->message];
    }
}
