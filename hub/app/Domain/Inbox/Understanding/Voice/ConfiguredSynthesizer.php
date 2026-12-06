<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

/**
 * El motor de voz elegido en Plataforma → Ajustes → IA (`ai.voice_engine`), leído en cada llamada. Ligado como
 * `VoiceSynthesizer` en el proveedor de la bandeja.
 */
final class ConfiguredSynthesizer implements VoiceSynthesizer
{
    public function __construct(private readonly LocalSynthesizer $local, private readonly ApiSynthesizer $api) {}

    public function synthesize(string $text, string $voice, float $speed, string $format): SynthesizedAudio
    {
        return match (VoiceSynthesis::engine()) {
            'local' => $this->local->synthesize($text, $voice, $speed, $format),
            'api' => $this->api->synthesize($text, $voice, $speed, $format),
            default => throw new SynthesisFailed('unavailable', 'La voz está apagada en la plataforma.'),
        };
    }

    public function catalog(): VoiceCatalog
    {
        return match (VoiceSynthesis::engine()) {
            'local' => $this->local->catalog(),
            'api' => $this->api->catalog(),
            default => VoiceCatalog::unavailable('off', 'off'),
        };
    }
}
