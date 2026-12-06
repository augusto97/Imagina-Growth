<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

/**
 * Una voz del catálogo (0.24.0). `state`: `ready` (lista), `loading` (descargándose), `idle` (se descarga la primera vez
 * que se usa), `failed` (la descarga falló; se reintenta sola). Las del proveedor externo siempre están `ready`.
 */
final readonly class VoiceInfo
{
    /**
     * @param  array<string, string>|null  $license
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $accent = '',
        public string $gender = '',
        public string $state = 'ready',
        public ?string $error = null,
        public ?array $license = null,
        public string $attribution = '',
        public int $size = 0,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'accent' => $this->accent,
            'gender' => $this->gender,
            'state' => $this->state,
            'installed' => $this->state === 'ready',
            'size' => $this->size,
            'license' => $this->license,
            'attribution' => $this->attribution,
        ];
    }
}
