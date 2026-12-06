<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Transcription;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Transcribe en el servicio de ML de este servidor (`hub/ml`, `POST /v1/transcribe`, faster-whisper en CPU con int8):
 * sin costo por nota y sin mandar el audio a nadie. El modelo (`base` o `small`) se elige en Plataforma → Ajustes → IA;
 * la primera vez el servicio lo descarga y, mientras carga, responde 503 (la cola lo vuelve a intentar).
 */
final class LocalTranscriber implements VoiceTranscriber
{
    public const MODELS = ['base', 'small'];

    public static function configured(): bool
    {
        return (string) config('igr-predictions.ml.token') !== '' && (string) config('igr-predictions.ml.url') !== '';
    }

    public static function model(): string
    {
        $model = (string) config('igr-ai.media.transcription.local_model', 'base');

        return in_array($model, self::MODELS, true) ? $model : 'base';
    }

    public function transcribe(string $bytes, string $mime, string $language, int $maxSeconds): Transcript
    {
        if (! self::configured()) {
            throw new TranscriptionFailed('unavailable', 'El servicio de ML no está configurado (IGR_ML_URL e IGR_ML_TOKEN).');
        }
        $query = http_build_query(['language' => $language, 'model' => self::model(), 'max_seconds' => $maxSeconds]);
        try {
            $response = Http::timeout((int) config('igr-ai.media.transcription.timeout', 120))->connectTimeout(3)->acceptJson()
                ->withHeaders(['X-IGR-ML-Token' => (string) config('igr-predictions.ml.token')])
                ->withBody($bytes, $mime !== '' ? $mime : 'application/octet-stream')
                ->post(self::url('/v1/transcribe').'?'.$query);
        } catch (ConnectionException $e) {
            throw new TranscriptionFailed('unavailable', 'El servicio de ML no respondió.', true, $e);
        } catch (Throwable $e) {
            throw new TranscriptionFailed('unavailable', class_basename($e), true, $e);
        }
        if ($response->status() === 503) {
            throw new TranscriptionFailed('unavailable', 'El servicio de ML está preparando el modelo de voz.', true);
        }
        if (! $response->successful()) {
            $reason = $response->json('detail.reason');
            $reason = is_string($reason) && in_array($reason, ['too_long', 'too_large', 'unsupported', 'empty'], true) ? $reason : 'provider';

            throw new TranscriptionFailed($reason, 'HTTP '.$response->status(), $response->serverError());
        }
        $text = $response->json('text');
        if (! is_string($text) || trim($text) === '') {
            throw new TranscriptionFailed('empty');
        }
        $duration = $response->json('duration');
        $lang = $response->json('language');

        return new Transcript($text, 'local', is_string($lang) ? $lang : $language, is_numeric($duration) ? (float) $duration : null, 'whisper-'.self::model());
    }

    /**
     * En qué está el modelo de voz del servicio (sin cargarlo): `ready`, `loading` (o todavía sin pedir), `failed`,
     * `down` o `off` sin el servicio. Para la revisión de la instalación.
     *
     * @return array{state: string, error: string|null}
     */
    public static function status(): array
    {
        if (! self::configured()) {
            return ['state' => 'off', 'error' => null];
        }
        try {
            $response = Http::timeout(3)->connectTimeout(2)->acceptJson()
                ->withHeaders(['X-IGR-ML-Token' => (string) config('igr-predictions.ml.token')])->get(self::url('/v1/transcribe/status'));
        } catch (Throwable) {
            return ['state' => 'down', 'error' => null];
        }
        if (! $response->successful()) {
            return ['state' => 'down', 'error' => 'HTTP '.$response->status()];
        }
        $model = (array) ($response->json('models.'.self::model()) ?? []);
        $state = match ((string) ($model['state'] ?? 'down')) {
            'ready' => 'ready',
            'loading', 'idle' => 'loading',
            'failed' => 'failed',
            default => 'down',
        };
        $error = $model['error'] ?? null;

        return ['state' => $state, 'error' => is_string($error) ? mb_substr($error, 0, 300) : null];
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('igr-predictions.ml.url'), '/').$path;
    }
}
