<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Transcription;

use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * Transcribe con un servicio compatible con `POST {url}/audio/transcriptions` (multipart: `file`, `model`, `language`,
 * `response_format=verbose_json`; clave como `Authorization: Bearer`), el formato que usan varios proveedores. La URL
 * base, la clave y el modelo se eligen en Plataforma → Ajustes → IA. La URL la elige un administrador y sale por
 * `SafeHttp` (solo HTTPS públicas, sin redirecciones) como toda salida a una dirección que no es nuestra.
 */
final class ApiTranscriber implements VoiceTranscriber
{
    public static function configured(): bool
    {
        return (string) config('igr-ai.media.transcription.api_url') !== '' && (string) config('igr-ai.media.transcription.api_key') !== '';
    }

    public function transcribe(string $bytes, string $mime, string $language, int $maxSeconds): Transcript
    {
        if (! self::configured()) {
            throw new TranscriptionFailed('unavailable', 'Falta la URL o la clave del servicio de transcripción.');
        }
        $url = rtrim((string) config('igr-ai.media.transcription.api_url'), '/').'/audio/transcriptions';
        $model = (string) config('igr-ai.media.transcription.api_model', 'whisper-1') ?: 'whisper-1';
        try {
            $response = SafeHttp::for($url)->timeout((int) config('igr-ai.media.transcription.timeout', 120))->acceptJson()
                ->withToken((string) config('igr-ai.media.transcription.api_key'))
                ->attach('file', $bytes, 'nota.'.self::extension($mime), ['Content-Type' => $mime !== '' ? $mime : 'application/octet-stream'])
                ->post($url, ['model' => $model, 'language' => $language, 'response_format' => 'verbose_json']);
        } catch (UnsafeUrl $e) {
            throw new TranscriptionFailed('unavailable', 'La URL del servicio de transcripción no es una dirección pública con https.', false, $e);
        } catch (ConnectionException $e) {
            throw new TranscriptionFailed('unavailable', 'El servicio de transcripción no respondió.', true, $e);
        } catch (Throwable $e) {
            throw new TranscriptionFailed('provider', class_basename($e), true, $e);
        }
        if (! $response->successful()) {
            // 413: el proveedor no recibe archivos tan grandes. 429 y 5xx se reintentan; el resto (clave, modelo) no.
            $reason = $response->status() === 413 ? 'too_large' : ($response->status() === 429 || $response->serverError() ? 'unavailable' : 'provider');

            throw new TranscriptionFailed($reason, 'HTTP '.$response->status(), $reason === 'unavailable');
        }
        $text = $response->json('text');
        if (! is_string($text) || trim($text) === '') {
            throw new TranscriptionFailed('empty');
        }
        $duration = $response->json('duration');
        if (is_numeric($duration) && (float) $duration > $maxSeconds) {
            // El proveedor no sabe del tope: si el audio pasaba del tope (no se pudo medir antes), igual no se guarda.
            throw new TranscriptionFailed('too_long');
        }
        $lang = $response->json('language');

        return new Transcript($text, 'api', is_string($lang) ? self::language($lang, $language) : $language, is_numeric($duration) ? (float) $duration : null, $model);
    }

    private static function extension(string $mime): string
    {
        return match (true) {
            str_contains($mime, 'ogg') => 'ogg',
            str_contains($mime, 'mpeg'), str_contains($mime, 'mp3') => 'mp3',
            str_contains($mime, 'mp4'), str_contains($mime, 'm4a'), str_contains($mime, 'aac') => 'm4a',
            str_contains($mime, 'wav') => 'wav',
            str_contains($mime, 'webm') => 'webm',
            str_contains($mime, 'amr') => 'amr',
            default => 'ogg',
        };
    }

    /** Algunos proveedores dicen el idioma con su nombre en inglés («spanish»). */
    private static function language(string $value, string $fallback): string
    {
        $value = strtolower(trim($value));

        return match (true) {
            $value === 'spanish' => 'es',
            preg_match('/^[a-z]{2}(-[a-z]{2})?$/', $value) === 1 => $value,
            default => $fallback,
        };
    }
}
