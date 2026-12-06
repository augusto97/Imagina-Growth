<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

/** Un audio generado (0.24.0): los bytes, su tipo, cuánto dura, con qué voz y qué motor. Nunca se guarda solo: lo sube `InboxMedia`. */
final readonly class SynthesizedAudio
{
    public function __construct(
        public string $bytes,
        public string $mime,
        public float $seconds,
        public string $voice,
        public string $engine,
        public string $format,
    ) {}

    public function extension(): string
    {
        return match (true) {
            str_contains($this->mime, 'ogg') => 'ogg',
            str_contains($this->mime, 'aac') => 'aac',
            str_contains($this->mime, 'mpeg') => 'mp3',
            default => 'm4a',
        };
    }
}
