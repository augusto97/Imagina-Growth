<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

/**
 * Las voces que ofrece el motor elegido y en qué está (0.24.0). `state` es el de la voz por defecto: `ready`, `loading`,
 * `idle`, `failed`; o el del motor: `off` (apagada o sin el servicio de ML configurado), `missing` (el servicio no tiene
 * Piper), `down` (no responde) o `incomplete` (el proveedor externo sin URL o sin clave).
 */
final readonly class VoiceCatalog
{
    /**
     * @param  list<VoiceInfo>  $voices
     */
    public function __construct(
        public string $engine,
        public string $state,
        public string $default = '',
        public array $voices = [],
        public ?string $error = null,
    ) {}

    public static function unavailable(string $engine, string $state, ?string $error = null): self
    {
        return new self($engine, $state, '', [], $error);
    }

    public function find(string $key): ?VoiceInfo
    {
        foreach ($this->voices as $voice) {
            if ($voice->key === $key) {
                return $voice;
            }
        }

        return null;
    }

    /** La voz que de verdad se usa: la pedida si existe, si no la de por defecto. */
    public function resolve(string $key): string
    {
        return $key !== '' && $this->find($key) !== null ? $key : $this->default;
    }

    /** ¿Se puede generar voz ya con la voz por defecto? */
    public function usable(): bool
    {
        return $this->state === 'ready';
    }

    /** @return array{engine: string, state: string, error: string|null, default: string, voices: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'engine' => $this->engine,
            'state' => $this->state,
            'error' => $this->error,
            'default' => $this->default,
            'voices' => array_map(fn (VoiceInfo $v) => $v->toArray(), $this->voices),
        ];
    }
}
