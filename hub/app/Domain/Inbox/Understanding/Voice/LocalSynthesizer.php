<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

use App\Domain\Inbox\Understanding\Transcription\LocalTranscriber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * La voz en el servicio de ML de este servidor (`hub/ml`, Piper en CPU como programa aparte): sin costo por respuesta y
 * sin mandar el texto a nadie. Cada voz se descarga una vez (40 a 75 MB) y, mientras tanto, el servicio responde 503 y
 * sale el texto. Usa la misma URL y el mismo token que la transcripción (`IGR_ML_URL`, `IGR_ML_TOKEN`).
 */
final class LocalSynthesizer implements VoiceSynthesizer
{
    public static function configured(): bool
    {
        return LocalTranscriber::configured();
    }

    public function synthesize(string $text, string $voice, float $speed, string $format): SynthesizedAudio
    {
        if (! self::configured()) {
            throw new SynthesisFailed('unavailable', 'El servicio de ML no está configurado (IGR_ML_URL e IGR_ML_TOKEN).');
        }
        $wanted = $voice !== '' ? $voice : VoiceSynthesis::defaultVoice();
        $response = $this->speak($text, $wanted, $speed, $format);
        if ($response->status() === 422 && $response->json('detail.reason') === 'unknown_voice' && $wanted !== '') {
            // La voz guardada ya no está en el catálogo del servicio: la de por defecto del servicio.
            $response = $this->speak($text, '', $speed, $format);
        }
        if ($response->status() === 504) {
            throw new SynthesisFailed('timeout', 'El servicio de ML tardó demasiado en generar la voz.');
        }
        if ($response->status() === 503) {
            $state = $response->json('detail.status');

            throw new SynthesisFailed('unavailable', 'La voz no está lista en el servicio de ML ('.(is_string($state) ? $state : 'HTTP 503').').');
        }
        if (! $response->successful() || $response->body() === '') {
            $reason = $response->json('detail.reason');

            throw new SynthesisFailed('error', 'HTTP '.$response->status().(is_string($reason) ? ' '.$reason : ''));
        }
        $mime = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        $seconds = $response->header('X-Igr-Seconds');
        $used = $response->header('X-Igr-Voice');

        return new SynthesizedAudio(
            $response->body(),
            $mime !== '' ? $mime : (VoiceSynthesis::FORMATS[$format] ?? 'audio/ogg'),
            is_numeric($seconds) ? (float) $seconds : AudioDuration::estimate($text, $speed),
            $used !== '' ? $used : $wanted,
            'local',
            $format,
        );
    }

    public function catalog(): VoiceCatalog
    {
        if (! self::configured()) {
            return VoiceCatalog::unavailable('local', 'off');
        }
        try {
            $response = Http::timeout(3)->connectTimeout(2)->acceptJson()->withHeaders(self::headers())->get(self::url('/v1/voices'));
        } catch (Throwable) {
            return VoiceCatalog::unavailable('local', 'down');
        }
        if (! $response->successful()) {
            return VoiceCatalog::unavailable('local', 'down', 'HTTP '.$response->status());
        }
        $voices = [];
        foreach ((array) $response->json('voices', []) as $row) {
            if (! is_array($row) || ! is_string($row['key'] ?? null)) {
                continue;
            }
            $state = in_array($row['state'] ?? null, ['ready', 'loading', 'idle', 'failed'], true) ? (string) $row['state'] : 'idle';
            $voices[] = new VoiceInfo(
                key: $row['key'],
                name: (string) ($row['name'] ?? $row['key']),
                accent: (string) ($row['accent'] ?? ''),
                gender: (string) ($row['gender'] ?? ''),
                state: $state,
                error: is_string($row['error'] ?? null) ? mb_substr($row['error'], 0, 300) : null,
                license: is_array($row['license'] ?? null) ? array_map('strval', $row['license']) : null,
                attribution: (string) ($row['attribution'] ?? ''),
                size: (int) ($row['size'] ?? 0),
            );
        }
        if ($response->json('available') === false) {
            return new VoiceCatalog('local', 'missing', '', $voices);
        }
        $catalog = new VoiceCatalog('local', 'idle', (string) $response->json('default', ''), $voices);
        $default = $catalog->find($catalog->resolve(VoiceSynthesis::defaultVoice()));

        return new VoiceCatalog('local', $default !== null ? $default->state : 'down', $default !== null ? $default->key : '', $voices, $default?->error);
    }

    /**
     * Empieza a descargar una voz (no espera). Devuelve su estado o null si el servicio no respondió o no la conoce.
     */
    public function install(string $key): ?string
    {
        if (! self::configured() || preg_match('/^[A-Za-z0-9._-]{1,40}$/', $key) !== 1) {
            return null;
        }
        try {
            $response = Http::timeout(5)->connectTimeout(2)->acceptJson()->withHeaders(self::headers())
                ->post(self::url('/v1/voices/'.rawurlencode($key).'/install'));
        } catch (Throwable) {
            return null;
        }
        $state = $response->json('state');

        return $response->successful() && is_string($state) ? $state : null;
    }

    private function speak(string $text, string $voice, float $speed, string $format): Response
    {
        try {
            return Http::timeout(VoiceSynthesis::timeout())->connectTimeout(3)->withHeaders(self::headers())
                ->post(self::url('/v1/speak'), ['text' => $text, 'voice' => $voice, 'speed' => VoiceSynthesis::speed($speed), 'format' => $format]);
        } catch (ConnectionException $e) {
            throw new SynthesisFailed(self::timedOut($e) ? 'timeout' : 'unavailable', 'El servicio de ML no respondió.', $e);
        } catch (Throwable $e) {
            throw new SynthesisFailed('unavailable', class_basename($e), $e);
        }
    }

    public static function timedOut(Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'curl error 28') || str_contains($message, 'timed out');
    }

    /** @return array<string, string> */
    private static function headers(): array
    {
        return ['X-IGR-ML-Token' => (string) config('igr-predictions.ml.token')];
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('igr-predictions.ml.url'), '/').$path;
    }
}
