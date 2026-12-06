<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Transcription;

/** Lo que dijo el cliente en una nota de voz (0.16.0). `duration` en segundos, si el proveedor la dice. */
final readonly class Transcript
{
    public function __construct(
        public string $text,
        public string $provider,
        public ?string $language = null,
        public ?float $duration = null,
        public ?string $model = null,
    ) {}

    /** @return array<string, mixed> lo que se guarda en `payload.transcript` */
    public function toPayload(): array
    {
        return [
            'status' => 'done',
            'text' => mb_substr(trim($this->text), 0, 4000),
            'language' => $this->language !== null ? mb_substr($this->language, 0, 8) : null,
            'duration' => $this->duration !== null ? round($this->duration, 1) : null,
            'provider' => $this->provider,
            'model' => $this->model !== null ? mb_substr($this->model, 0, 80) : null,
        ];
    }
}
