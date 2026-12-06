<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\ImaginaWhats;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Net\SafeHttp;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Los archivos que manda el cliente por Imagina Whats (0.22.1): foto, nota de voz, video o documento.
 *
 * El `Message` de Imagina Whats trae `attachments[] {url, mime, size, name, transcript}` con una URL que caduca a los
 * 30 minutos. En la práctica esa URL puede venir vacía (Imagina Whats todavía está bajando el archivo de WhatsApp
 * cuando avisa), con `http://` (su servidor detrás de un proxy), relativa, con una redirección al almacenamiento o
 * vencida cuando la cola se atrasa. Por eso:
 *
 * 1. `attachment()` lee el adjunto con los nombres de campo que se han visto y el tipo del mensaje si no hay MIME.
 * 2. `fetch()` baja la URL del webhook (absoluta, con `https` si es del servidor de Imagina Whats) siguiendo hasta
 *    `MAX_REDIRECTS` redirecciones, cada una revisada con `SafeHttp`; la clave del cliente solo va al servidor de
 *    Imagina Whats (`igr-messaging.imagina_whats.url`), nunca a otro dominio.
 * 3. Si no sirve, pide el mensaje otra vez (`GET /messages/{id}`, `wa.read`) para tener una URL nueva y la baja.
 * 4. Si el archivo aún no está, responde `pending` y `StoreInboundMedia` vuelve a intentar más tarde.
 */
final class ImaginaWhatsMedia
{
    public const MAX_REDIRECTS = 3;

    /** Tipo del mensaje de Imagina Whats → tipo de la bandeja, cuando el adjunto no dice su MIME. */
    public const TYPES = [
        'image' => 'image', 'photo' => 'image', 'sticker' => 'sticker',
        'audio' => 'audio', 'ptt' => 'audio', 'voice' => 'audio', 'voice_note' => 'audio',
        'video' => 'video', 'gif' => 'video',
        'document' => 'document', 'file' => 'document',
    ];

    /** MIME de respaldo por tipo (solo para elegir el tipo de la burbuja; el archivo dice el suyo al bajarlo). */
    private const FALLBACK_MIME = ['image' => 'image/jpeg', 'sticker' => 'image/webp', 'audio' => 'audio/ogg', 'video' => 'video/mp4'];

    /**
     * El primer adjunto de un `Message` (o null si el mensaje no trae archivo). `expected` dice si el tipo del mensaje
     * es de archivo aunque todavía no venga la URL.
     *
     * @param  array<string, mixed>  $payload
     * @return array{url: string|null, mime: string|null, transcript: string|null, kind: string|null}|null
     */
    public static function attachment(array $payload): ?array
    {
        $list = $payload['attachments'] ?? $payload['media'] ?? null;
        $first = null;
        if (is_array($list)) {
            $first = array_is_list($list) ? ($list[0] ?? null) : $list;
        }
        $first = is_array($first) ? $first : [];
        $url = self::firstString($first, ['url', 'download_url', 'media_url', 'link', 'href'])
            ?? self::firstString($payload, ['media_url', 'attachment_url']);
        $mime = self::firstString($first, ['mime', 'mime_type', 'mimetype', 'content_type', 'type_mime'])
            ?? self::firstString($payload, ['media_mime', 'mime']);
        $transcript = self::firstString($first, ['transcript', 'transcription']);
        $type = is_string($payload['type'] ?? null) ? strtolower($payload['type']) : '';
        $kind = self::TYPES[$type] ?? null;
        if ($url === null && $mime === null && $first === [] && $kind === null) {
            return null;
        }
        if ($mime === null && $kind !== null) {
            $mime = self::FALLBACK_MIME[$kind] ?? null;
        }

        return ['url' => $url, 'mime' => $mime !== null ? strtolower($mime) : null, 'transcript' => $transcript, 'kind' => $kind];
    }

    /**
     * Baja el archivo de un entrante. `$sizeGuard` corta la descarga si el encabezado anuncia más del tope (lanza
     * `RuntimeException('too_large')`, que se deja subir).
     */
    public static function fetch(ChannelAccount $account, ?string $url, ?string $messageId, callable $sizeGuard): ImaginaWhatsDownload
    {
        $key = $account->credential('api_key');
        $url = self::absolute($url);
        $status = null;
        if ($url !== null) {
            $response = self::get($url, $key, $sizeGuard);
            if ($response?->successful()) {
                return ImaginaWhatsDownload::ok($response);
            }
            $status = $response?->status();
        }
        // La URL del webhook no vino, venció o pedía la clave: se pide el mensaje otra vez para tener una nueva.
        $client = $key !== null ? new ImaginaWhatsClient($key) : null;
        if ($client === null || $messageId === null || $messageId === '') {
            return ImaginaWhatsDownload::failed($status === null || $status >= 500);
        }
        try {
            $fresh = self::attachment($client->message($messageId));
        } catch (ImaginaWhatsError $e) {
            Log::info('igr.imagina_whats.media_lookup_failed', ['code' => $e->errorCode, 'status' => $e->status]);

            return ImaginaWhatsDownload::failed($e->retryable());
        }
        $freshUrl = self::absolute($fresh['url'] ?? null);
        if ($freshUrl === null) {
            // Imagina Whats todavía no tiene el archivo (lo está bajando de WhatsApp): se reintenta más tarde.
            return ImaginaWhatsDownload::pending();
        }
        if ($freshUrl !== $url) {
            $response = self::get($freshUrl, $key, $sizeGuard);
            if ($response?->successful()) {
                return ImaginaWhatsDownload::ok($response);
            }
            $status = $response?->status();
        }

        return ImaginaWhatsDownload::failed($status === null || $status >= 500);
    }

    /** La URL absoluta (las relativas son del servidor de Imagina Whats), con `https` si es de ese servidor. */
    public static function absolute(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        $base = self::base();
        if (str_starts_with($url, '//')) {
            $url = 'https:'.$url;
        } elseif (str_starts_with($url, '/')) {
            $url = $base['origin'].$url;
        } elseif (! preg_match('#^https?://#i', $url)) {
            return null;
        }
        if ($base['host'] !== '' && self::host($url) === $base['host'] && str_starts_with(strtolower($url), 'http://')) {
            $url = 'https://'.substr($url, strlen('http://'));
        }

        return $url;
    }

    /** ¿La URL es del servidor de Imagina Whats (el único que recibe la clave)? */
    public static function ownHost(string $url): bool
    {
        $host = self::base()['host'];

        return $host !== '' && self::host($url) === $host && str_starts_with(strtolower($url), 'https://');
    }

    /** GET con las redirecciones revisadas una por una; null si no se pudo conectar o la URL no es segura. */
    private static function get(string $url, ?string $key, callable $sizeGuard): ?Response
    {
        try {
            for ($hop = 0; ; $hop++) {
                $request = SafeHttp::for($url, false)->withOptions(['on_headers' => $sizeGuard])->timeout(30);
                if ($key !== null && self::ownHost($url)) {
                    $request = $request->withToken($key)->withHeaders(['Accept' => '*/*']);
                }
                $response = $request->get($url);
                $location = $response->header('Location');
                if (! $response->redirect() || $location === '' || $hop >= self::MAX_REDIRECTS) {
                    return $response;
                }
                $next = self::absolute(self::resolve($url, $location));
                if ($next === null) {
                    return $response;
                }
                $url = $next;
            }
        } catch (Throwable $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause->getMessage() === 'too_large') {
                    throw $e;
                }
            }
            Log::info('igr.imagina_whats.media_download_failed', ['host' => self::host($url), 'error' => class_basename($e)]);

            return null;
        }
    }

    /** Una redirección relativa contra la URL de donde vino. */
    private static function resolve(string $from, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $parts = parse_url($from);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($parts['scheme'] ?? 'https').':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }
        $dir = rtrim(dirname((string) ($parts['path'] ?? '/')), '/');

        return $origin.$dir.'/'.$location;
    }

    /** @return array{origin: string, host: string} */
    private static function base(): array
    {
        $url = rtrim((string) config('igr-messaging.imagina_whats.url'), '/');
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'])) {
            return ['origin' => '', 'host' => ''];
        }

        return ['origin' => 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''), 'host' => strtolower($parts['host'])];
    }

    private static function host(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    /**
     * @param  array<mixed>  $from
     * @param  list<string>  $keys
     */
    private static function firstString(array $from, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (is_string($from[$key] ?? null) && trim($from[$key]) !== '') {
                return trim($from[$key]);
            }
        }

        return null;
    }
}
