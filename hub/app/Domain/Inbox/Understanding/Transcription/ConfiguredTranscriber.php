<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Transcription;

use App\Domain\Inbox\Understanding\MediaUnderstanding;

/**
 * El transcriptor elegido en Plataforma → Ajustes → IA, leído en cada llamada (el ajuste cambia en caliente). Ligado como
 * `VoiceTranscriber` en el proveedor de la bandeja.
 */
final class ConfiguredTranscriber implements VoiceTranscriber
{
    public function __construct(private readonly LocalTranscriber $local, private readonly ApiTranscriber $api) {}

    public function transcribe(string $bytes, string $mime, string $language, int $maxSeconds): Transcript
    {
        return match (MediaUnderstanding::transcriptionProvider()) {
            'local' => $this->local->transcribe($bytes, $mime, $language, $maxSeconds),
            'api' => $this->api->transcribe($bytes, $mime, $language, $maxSeconds),
            default => throw new TranscriptionFailed('off'),
        };
    }
}
