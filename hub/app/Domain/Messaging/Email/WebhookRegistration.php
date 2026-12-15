<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

/**
 * Cómo quedó el aviso de entregas, rebotes, quejas y aperturas del proveedor (0.58.0). `config` son los datos que se
 * guardan cifrados en la cuenta (el ID del webhook, la llave pública, el secreto de firma). `needsManual`: el proveedor
 * no dejó registrarlo por la API con esa clave y el cliente lo crea allá con la URL. `problem`: por qué no quedó (se
 * guarda en `last_error`; «Comprobar conexión» lo reintenta).
 */
final class WebhookRegistration
{
    /** @param array<string, mixed> $config */
    public function __construct(
        public readonly bool $registered,
        public readonly bool $needsManual = false,
        public readonly ?string $problem = null,
        public readonly array $config = [],
    ) {}

    /** @param array<string, mixed> $config */
    public static function registered(array $config = []): self
    {
        return new self(true, false, null, $config);
    }

    public static function failed(string $problem): self
    {
        return new self(false, false, $problem);
    }

    public static function manual(string $problem): self
    {
        return new self(false, true, $problem);
    }

    /** @return array{registered: bool, url: string, needs_manual: bool, problem: string|null} */
    public function toArray(string $url): array
    {
        return ['registered' => $this->registered, 'url' => $url, 'needs_manual' => $this->needsManual, 'problem' => $this->problem];
    }
}
