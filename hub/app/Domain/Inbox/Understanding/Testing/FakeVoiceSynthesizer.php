<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Testing;

use App\Domain\Inbox\Understanding\Voice\SynthesisFailed;
use App\Domain\Inbox\Understanding\Voice\SynthesizedAudio;
use App\Domain\Inbox\Understanding\Voice\VoiceCatalog;
use App\Domain\Inbox\Understanding\Voice\VoiceInfo;
use App\Domain\Inbox\Understanding\Voice\VoiceSynthesis;
use App\Domain\Inbox\Understanding\Voice\VoiceSynthesizer;

/**
 * Doble de `VoiceSynthesizer` para las pruebas: devuelve unos bytes de audio de mentira (o falla con un motivo) y guarda
 * lo que recibió, sin servicio de ML ni proveedor.
 *
 *     $voz = FakeVoiceSynthesizer::install();
 *     $voz->failsWith('timeout');
 */
final class FakeVoiceSynthesizer implements VoiceSynthesizer
{
    /** @var list<array{text: string, voice: string, speed: float, format: string}> */
    public array $calls = [];

    private ?SynthesisFailed $failure = null;

    private string $state = 'ready';

    public static function install(): self
    {
        $fake = new self;
        app()->instance(VoiceSynthesizer::class, $fake);

        return $fake;
    }

    public function failsWith(string $reason): self
    {
        $this->failure = new SynthesisFailed($reason);

        return $this;
    }

    public function works(): self
    {
        $this->failure = null;

        return $this;
    }

    public function state(string $state): self
    {
        $this->state = $state;

        return $this;
    }

    public function synthesize(string $text, string $voice, float $speed, string $format): SynthesizedAudio
    {
        $this->calls[] = ['text' => $text, 'voice' => $voice, 'speed' => $speed, 'format' => $format];
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $mime = VoiceSynthesis::FORMATS[$format] ?? 'audio/ogg';

        return new SynthesizedAudio(($format === 'ogg_opus' ? 'OggS' : 'ftyp').str_repeat("\0", 64), $mime, 2.4, $this->catalog()->resolve($voice), 'fake', $format);
    }

    public function catalog(): VoiceCatalog
    {
        return new VoiceCatalog('fake', $this->state, 'aldo', [
            new VoiceInfo('aldo', 'Aldo', 'MX', 'male', $this->state),
            new VoiceInfo('elena', 'Elena', 'ES', 'female', $this->state),
        ]);
    }
}
