<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Transcription;

/**
 * Pasa una nota de voz a texto (0.16.0). Lo implementan el servicio de ML de este servidor (`LocalTranscriber`) y una API
 * compatible con `/audio/transcriptions` (`ApiTranscriber`); `ConfiguredTranscriber` elige según Plataforma → Ajustes →
 * IA. En las pruebas, `Testing\FakeVoiceTranscriber::install()`.
 */
interface VoiceTranscriber
{
    /** @throws TranscriptionFailed */
    public function transcribe(string $bytes, string $mime, string $language, int $maxSeconds): Transcript;
}
