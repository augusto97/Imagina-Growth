<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

/**
 * Convierte en audio lo que el agente va a decir (0.24.0, docs/diseno/voz.md §3.2). El texto llega ya preparado por
 * `SpeechText` (sin enlaces, códigos ni formato; dinero, horas y porcentajes en palabras): el sintetizador solo lo dice.
 *
 * - `LocalSynthesizer`: el servicio de ML de este servidor (`POST {IGR_ML_URL}/v1/speak`, Piper en CPU).
 * - `ApiSynthesizer`: un servicio compatible con `POST {url}/audio/speech`.
 * - `ConfiguredSynthesizer`: el que se eligió en Plataforma → Ajustes → IA (ligado como este contrato).
 * - `Testing\FakeVoiceSynthesizer::install()` en las pruebas.
 */
interface VoiceSynthesizer
{
    /**
     * @param  string  $voice  clave de la voz; vacía = la de la plataforma
     * @param  float  $speed  0,8 a 1,25 (1 = normal)
     * @param  string  $format  `ogg_opus` (WhatsApp) o `m4a` (la web y los canales que no muestran Opus)
     *
     * @throws SynthesisFailed con `unavailable`, `timeout` o `error`
     */
    public function synthesize(string $text, string $voice, float $speed, string $format): SynthesizedAudio;

    /** Las voces que hay, su estado y la de por defecto (sin generar audio). */
    public function catalog(): VoiceCatalog;
}
