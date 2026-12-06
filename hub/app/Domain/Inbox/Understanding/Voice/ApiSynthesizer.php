<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * La voz con un servicio compatible con `POST {url}/audio/speech` (JSON `model`, `input`, `voice`, `response_format`
 * `opus` o `aac`, `speed`; clave como `Authorization: Bearer`), el formato que usan varios proveedores. La URL, la clave,
 * el modelo y las voces se eligen en Plataforma → Ajustes → IA; la URL sale por `SafeHttp` (solo HTTPS públicas, sin
 * redirecciones). El proveedor recibe el texto de las respuestas: va como encargado en el aviso de privacidad.
 */
final class ApiSynthesizer implements VoiceSynthesizer
{
    public static function configured(): bool
    {
        return (string) config('igr-ai.voice.api_url') !== '' && (string) config('igr-ai.voice.api_key') !== '';
    }

    /**
     * Las voces del proveedor (`ai.voice_api_voices`, separadas por comas).
     *
     * @return list<string>
     */
    public static function voiceNames(): array
    {
        $names = [];
        foreach (explode(',', (string) config('igr-ai.voice.api_voices', '')) as $name) {
            $name = trim($name);
            if (preg_match('/^[A-Za-z0-9._-]{1,40}$/', $name) === 1 && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    public function synthesize(string $text, string $voice, float $speed, string $format): SynthesizedAudio
    {
        if (! self::configured()) {
            throw new SynthesisFailed('unavailable', 'Falta la URL o la clave del servicio de voz.');
        }
        $catalog = $this->catalog();
        $voice = $catalog->resolve($voice !== '' ? $voice : VoiceSynthesis::defaultVoice());
        if ($voice === '') {
            throw new SynthesisFailed('unavailable', 'Falta elegir las voces del servicio de voz.');
        }
        $url = rtrim((string) config('igr-ai.voice.api_url'), '/').'/audio/speech';
        $model = (string) config('igr-ai.voice.api_model', 'tts-1') ?: 'tts-1';
        $wire = $format === 'ogg_opus' ? 'opus' : 'aac';
        try {
            $response = SafeHttp::for($url)->timeout(VoiceSynthesis::timeout())->connectTimeout(3)
                ->withToken((string) config('igr-ai.voice.api_key'))
                ->post($url, ['model' => $model, 'input' => $text, 'voice' => $voice, 'response_format' => $wire, 'speed' => VoiceSynthesis::speed($speed)]);
        } catch (UnsafeUrl $e) {
            throw new SynthesisFailed('unavailable', 'La URL del servicio de voz no es una dirección pública con https.', $e);
        } catch (ConnectionException $e) {
            throw new SynthesisFailed(LocalSynthesizer::timedOut($e) ? 'timeout' : 'unavailable', 'El servicio de voz no respondió.', $e);
        } catch (Throwable $e) {
            throw new SynthesisFailed('error', class_basename($e), $e);
        }
        if (! $response->successful() || $response->body() === '') {
            throw new SynthesisFailed($response->status() === 429 || $response->serverError() ? 'unavailable' : 'error', 'HTTP '.$response->status());
        }
        $bytes = $response->body();
        // Opus llega en un contenedor OGG; AAC, en ADTS (se reproduce en los navegadores como audio/aac).
        $mime = $format === 'ogg_opus' ? 'audio/ogg' : 'audio/aac';

        return new SynthesizedAudio($bytes, $mime, AudioDuration::of($bytes, $mime, $text, $speed), $voice, 'api', $format);
    }

    public function catalog(): VoiceCatalog
    {
        if (! self::configured()) {
            return VoiceCatalog::unavailable('api', 'incomplete');
        }
        $names = self::voiceNames();
        if ($names === []) {
            return VoiceCatalog::unavailable('api', 'incomplete');
        }
        $voices = [];
        foreach ($names as $name) {
            $voices[] = new VoiceInfo($name, ucfirst($name));
        }
        $default = in_array(VoiceSynthesis::defaultVoice(), $names, true) ? VoiceSynthesis::defaultVoice() : $names[0];

        return new VoiceCatalog('api', 'ready', $default, $voices);
    }
}
