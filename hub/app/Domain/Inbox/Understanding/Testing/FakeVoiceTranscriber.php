<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Testing;

use App\Domain\Inbox\Understanding\Transcription\Transcript;
use App\Domain\Inbox\Understanding\Transcription\TranscriptionFailed;
use App\Domain\Inbox\Understanding\Transcription\VoiceTranscriber;

/**
 * Doble de `VoiceTranscriber` para las pruebas: devuelve el texto del guion (o falla con un motivo) y guarda lo que
 * recibió, sin servicio de ML ni API.
 *
 *     FakeVoiceTranscriber::install()->says('Hola, ¿tienen la pintura azul?');
 */
final class FakeVoiceTranscriber implements VoiceTranscriber
{
    /** @var list<array{bytes: int, mime: string, language: string, max: int}> */
    public array $calls = [];

    private ?string $text = 'Hola, quería saber el precio';

    private ?TranscriptionFailed $failure = null;

    public static function install(): self
    {
        $fake = new self;
        app()->instance(VoiceTranscriber::class, $fake);

        return $fake;
    }

    public function says(string $text): self
    {
        [$this->text, $this->failure] = [$text, null];

        return $this;
    }

    public function failsWith(string $reason, bool $retryable = false): self
    {
        [$this->text, $this->failure] = [null, new TranscriptionFailed($reason, '', $retryable)];

        return $this;
    }

    public function transcribe(string $bytes, string $mime, string $language, int $maxSeconds): Transcript
    {
        $this->calls[] = ['bytes' => strlen($bytes), 'mime' => $mime, 'language' => $language, 'max' => $maxSeconds];
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return new Transcript((string) $this->text, 'fake', $language, 4.2, 'fake');
    }
}
