<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\ImaginaWhats;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Net\IpAddress;
use App\Support\Net\ResponseCap;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Los archivos que manda el cliente por Imagina Whats (0.22.1): foto, nota de voz, video o documento.
 *
 * El `Message` de Imagina Whats trae `attachments[] {url, mime, size, name, transcript}` con una URL que caduca a los
 * 30 minutos: un enlace firmado de su disco privado (`/storage/…?expires=…&signature=…`, la firma es de la ruta y la
 * consulta). En la práctica esa URL puede venir vacía (Imagina Whats todavía está bajando el archivo de WhatsApp
 * cuando avisa), con `http://` o con un dominio interno (el `APP_URL` de su servidor al armar el webhook en la cola),
 * relativa, con una redirección al almacenamiento, vencida cuando la cola se atrasa, o responder 404 un momento porque
 * el archivo aún se está escribiendo. Por eso:
 *
 * 1. `attachment()` lee el adjunto con los nombres de campo que se han visto y, si no hay MIME, el tipo del mensaje
 *    (`type` o `kind`) o la extensión del nombre.
 * 2. `fetch()` prueba las direcciones de `candidates()` (absolutas, con `https` y el dominio del servidor de Imagina
 *    Whats si venían con uno interno) siguiendo hasta `MAX_REDIRECTS` redirecciones; la clave del cliente solo va al
 *    servidor de Imagina Whats (`igr-messaging.imagina_whats.url`), nunca a otro dominio, y los demás dominios van con
 *    `SafeHttp`. Una página (el inicio de sesión), un JSON o una respuesta vacía no cuentan como el archivo.
 * 3. Si no sirve, pide el mensaje otra vez (`GET /messages/{id}`, `wa.read`) para tener una URL nueva y la baja.
 * 4. Si el archivo aún no está, responde `pending` (o una falla con `retry`) y `StoreInboundMedia` vuelve a intentar
 *    más tarde. Cada falla dice por qué (`ImaginaWhatsDownload::PROBLEMS`, 0.23.4) y la bandeja lo muestra.
 */
final class ImaginaWhatsMedia
{
    public const MAX_REDIRECTS = 3;

    /** Lo que puede tardar un intento completo (todas las direcciones y la API); el job tiene 90 s. */
    public const BUDGET_SECONDS = 70;

    /** Tipo del mensaje de Imagina Whats → tipo de la bandeja, cuando el adjunto no dice su MIME. */
    public const TYPES = [
        'image' => 'image', 'photo' => 'image', 'sticker' => 'sticker',
        'audio' => 'audio', 'ptt' => 'audio', 'voice' => 'audio', 'voice_note' => 'audio',
        'video' => 'video', 'gif' => 'video',
        'document' => 'document', 'file' => 'document',
    ];

    /** MIME de respaldo por tipo (solo para elegir el tipo de la burbuja; el archivo dice el suyo al bajarlo). */
    private const FALLBACK_MIME = ['image' => 'image/jpeg', 'sticker' => 'image/webp', 'audio' => 'audio/ogg', 'video' => 'video/mp4'];

    /** MIME por extensión, cuando el adjunto no dice el suyo. */
    private const EXTENSIONS = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac',
        'mp4' => 'video/mp4', '3gp' => 'video/3gpp', 'pdf' => 'application/pdf',
    ];

    /**
     * El primer adjunto de un `Message` (o null si el mensaje no trae archivo). `expected` dice si el tipo del mensaje
     * es de archivo aunque todavía no venga la URL.
     *
     * @param  array<string, mixed>  $payload
     * @return array{url: string|null, mime: string|null, transcript: string|null, kind: string|null, name: string|null}|null
     */
    public static function attachment(array $payload): ?array
    {
        $list = $payload['attachments'] ?? $payload['attachment'] ?? $payload['media'] ?? null;
        $first = null;
        if (is_array($list)) {
            $first = array_is_list($list) ? ($list[0] ?? null) : $list;
        }
        $first = is_array($first) ? $first : [];
        $url = self::firstString($first, ['url', 'download_url', 'media_url', 'file_url', 'signed_url', 'temporary_url', 'link', 'href', 'src'])
            ?? self::firstString($payload, ['media_url', 'attachment_url']);
        $mime = self::firstString($first, ['mime', 'mime_type', 'mimetype', 'content_type', 'type_mime'])
            ?? self::firstString($payload, ['media_mime', 'mime']);
        $transcript = self::firstString($first, ['transcript', 'transcription']);
        // El tipo: el del mensaje (`ptt`, `image`…) o, si es genérico (`media`), el `kind` o el tipo del adjunto.
        $kind = null;
        foreach ([$payload['type'] ?? null, $payload['kind'] ?? null, $payload['media_type'] ?? null, $first['type'] ?? null, $first['kind'] ?? null] as $candidate) {
            if (is_string($candidate) && isset(self::TYPES[strtolower($candidate)])) {
                $kind = self::TYPES[strtolower($candidate)];
                break;
            }
        }
        if ($url === null && $mime === null && $first === [] && $kind === null) {
            return null;
        }
        $name = self::firstString($first, ['name', 'filename', 'file_name']);
        if ($mime === null) {
            $mime = self::mimeFromName($name ?? (string) parse_url((string) $url, PHP_URL_PATH));
        }
        if ($mime === null && $kind !== null) {
            $mime = self::FALLBACK_MIME[$kind] ?? null;
        }

        return ['url' => $url, 'mime' => $mime !== null ? strtolower($mime) : null, 'transcript' => $transcript, 'kind' => $kind, 'name' => $name];
    }

    /**
     * Baja el archivo de un entrante. `$sizeGuard` corta la descarga si el encabezado anuncia más del tope (lanza
     * `RuntimeException('too_large')`, que se deja subir). Un intento completo no pasa de `BUDGET_SECONDS` (el job tiene
     * 90 s: si lo mataran por tiempo, el chat se quedaría esperando).
     */
    public static function fetch(ChannelAccount $account, ?string $url, ?string $messageId, callable $sizeGuard): ImaginaWhatsDownload
    {
        $key = $account->credential('api_key');
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        $tried = [];
        $last = null;
        foreach (self::candidates($url) as $candidate) {
            $tried[] = $candidate;
            $result = self::download($candidate, $key, $sizeGuard, $deadline);
            if ($result->response !== null) {
                return $result;
            }
            $last = $result;
        }
        // La URL del webhook no vino, no sirvió o venció: se pide el mensaje otra vez para tener una nueva.
        if ($key === null || $messageId === null || $messageId === '') {
            return self::logged($last ?? ImaginaWhatsDownload::failed(false, 'not_ready'));
        }
        try {
            $fresh = (new ImaginaWhatsClient($key))->message($messageId);
        } catch (ImaginaWhatsError $e) {
            return self::logged(self::lookupFailure($e));
        }
        if (! empty($fresh['locked_at'])) {
            // Imagina Whats oculta el cuerpo y los adjuntos de un entrante bloqueado (plan, créditos o bandeja apagada).
            return self::logged(ImaginaWhatsDownload::failed(false, 'locked'));
        }
        $fresh = self::candidates(self::attachment($fresh)['url'] ?? null);
        if ($fresh === []) {
            // Imagina Whats todavía no tiene el archivo (lo está bajando de WhatsApp): se reintenta más tarde.
            return self::logged(ImaginaWhatsDownload::pending());
        }
        foreach (array_diff($fresh, $tried) as $candidate) {
            $result = self::download($candidate, $key, $sizeGuard, $deadline);
            if ($result->response !== null) {
                return $result;
            }
            $last = $result;
        }

        return self::logged($last ?? ImaginaWhatsDownload::failed(true, 'not_found'));
    }

    /**
     * Las direcciones que se prueban para un adjunto, en orden. Un enlace firmado de Imagina Whats (`/storage/…?expires=…
     * &signature=…`, el disco privado de Laravel) se firma sobre la ruta y la consulta, no sobre el dominio: si llega con
     * un dominio interno (`localhost`, una IP privada: el `APP_URL` del servidor de Imagina Whats al armar el webhook en
     * su cola) se pide al servidor de Imagina Whats configurado, y si llega con otro dominio, también se prueba allí.
     *
     * @return list<string>
     */
    public static function candidates(?string $url): array
    {
        $url = self::absolute($url);
        if ($url === null) {
            return [];
        }
        $base = self::base();
        $host = self::host($url);
        if ($base['host'] === '' || $host === $base['host']) {
            return [$url];
        }
        $parts = parse_url($url);
        $path = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
        $query = is_array($parts) ? (string) ($parts['query'] ?? '') : '';
        $internal = self::internalHost($host);
        if ($path === '' || (! $internal && ! preg_match('/(^|&)signature=/', $query))) {
            return [$url];
        }
        $rebased = $base['origin'].$path.($query !== '' ? '?'.$query : '');

        return $internal ? [$rebased] : [$url, $rebased];
    }

    /**
     * La URL absoluta, con `https` si es del servidor de Imagina Whats. Las relativas (con o sin `/` al comienzo) son de
     * ese servidor; otro esquema que no sea http(s) no sirve.
     */
    public static function absolute(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        $base = self::base();
        if (str_starts_with($url, '//')) {
            $url = 'https:'.$url;
        } elseif (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) && ! preg_match('#^https?://#i', $url)) {
            return null;
        } elseif (! preg_match('#^https?://#i', $url)) {
            if ($base['origin'] === '') {
                return null;
            }
            $url = $base['origin'].'/'.ltrim($url, '/');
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

    /** Una dirección: con la clave si es del servidor de Imagina Whats y, si así la niega, sin ella (un enlace firmado). */
    private static function download(string $url, ?string $key, callable $sizeGuard, float $deadline): ImaginaWhatsDownload
    {
        $result = self::get($url, $key, $sizeGuard, $deadline);
        if ($key !== null && self::ownHost($url) && in_array($result->status, [400, 401, 403], true)) {
            $result = self::get($url, null, $sizeGuard, $deadline);
        }

        return $result;
    }

    /**
     * GET con las redirecciones revisadas una por una. El servidor de Imagina Whats es configuración de la plataforma
     * (como su API, `ImaginaWhatsClient`); cualquier otro dominio va con `SafeHttp`.
     */
    private static function get(string $url, ?string $key, callable $sizeGuard, float $deadline): ImaginaWhatsDownload
    {
        $host = self::host($url);
        try {
            for ($hop = 0; ; $hop++) {
                $remaining = $deadline - microtime(true);
                if ($remaining < 2) {
                    return ImaginaWhatsDownload::failed(true, 'connection', null, $host);
                }
                $own = self::ownHost($url);
                // Tope real de bytes mientras baja (0.67.0, seguridad E4): Content-Length no basta.
                $request = ($own ? ResponseCap::apply(Http::withoutRedirecting(), InboxMedia::MAX_BYTES) : SafeHttp::for($url, false, InboxMedia::MAX_BYTES))
                    ->withOptions(['on_headers' => $sizeGuard])->withHeaders(['Accept' => '*/*'])
                    ->connectTimeout((int) max(1, min(10, $remaining)))->timeout((int) max(1, min(30, $remaining)));
                if ($own && $key !== null) {
                    $request = $request->withToken($key);
                }
                $response = $request->get($url);
                $location = $response->header('Location');
                if ($response->redirect() && $location !== '' && $hop < self::MAX_REDIRECTS) {
                    $next = self::absolute(self::resolve($url, $location));
                    if ($next !== null) {
                        $url = $next;
                        $host = self::host($url);

                        continue;
                    }
                }

                return self::judge($response, $host);
            }
        } catch (UnsafeUrl) {
            return ImaginaWhatsDownload::failed(false, 'unsafe_url', null, $host);
        } catch (Throwable $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause->getMessage() === 'too_large') {
                    throw $e;
                }
            }
            Log::info('igr.imagina_whats.media_connection_failed', ['host' => $host, 'error' => class_basename($e)]);

            return ImaginaWhatsDownload::failed(true, 'connection', null, $host);
        }
    }

    /**
     * ¿Lo que respondió es el archivo? Un 200 con una página (el inicio de sesión de Imagina Whats), un JSON o nada no lo
     * es: así se pide una URL nueva por la API en lugar de guardar una página. Un 404 puede ser que el archivo aún no
     * está escrito: se reintenta.
     */
    private static function judge(Response $response, string $host): ImaginaWhatsDownload
    {
        $status = $response->status();
        if (! $response->successful()) {
            $retry = in_array($status, [404, 408, 425, 429], true) || $status >= 500;

            return ImaginaWhatsDownload::failed($retry, in_array($status, [404, 410], true) ? 'not_found' : 'http', $status, $host);
        }
        $body = $response->body();
        $type = strtolower($response->header('Content-Type'));
        if ($body === '') {
            return ImaginaWhatsDownload::failed(true, 'empty', $status, $host);
        }
        if (str_starts_with($type, 'text/html') || preg_match('/^\s*<(!doctype\s+html|html[\s>])/i', substr($body, 0, 512))) {
            return ImaginaWhatsDownload::failed(false, 'login_page', $status, $host);
        }
        if (str_contains($type, 'json')) {
            return ImaginaWhatsDownload::failed(false, 'http', $status, $host);
        }

        return ImaginaWhatsDownload::ok($response);
    }

    /** Por qué no se pudo pedir el mensaje otra vez, en las palabras de `ImaginaWhatsDownload::PROBLEMS`. */
    private static function lookupFailure(ImaginaWhatsError $e): ImaginaWhatsDownload
    {
        $host = self::base()['host'];

        return match (true) {
            $e->errorCode === 'missing_ability' => ImaginaWhatsDownload::failed(false, 'key_permission', $e->status, $host),
            $e->errorCode === 'unauthenticated' || $e->status === 401 => ImaginaWhatsDownload::failed(false, 'key_invalid', $e->status, $host),
            $e->status === 404 => ImaginaWhatsDownload::failed(false, 'not_found', 404, $host),
            $e->errorCode === 'connection' => ImaginaWhatsDownload::failed(true, 'connection', null, $host),
            default => ImaginaWhatsDownload::failed($e->retryable(), 'http', $e->status > 0 ? $e->status : null, $host),
        };
    }

    /** Deja en el registro por qué no se pudo (sin la URL, que lleva la firma, ni la clave). */
    private static function logged(ImaginaWhatsDownload $result): ImaginaWhatsDownload
    {
        Log::info('igr.imagina_whats.media_download_failed', ['problem' => $result->problem, 'status' => $result->status, 'host' => $result->host, 'retry' => $result->retry]);

        return $result;
    }

    /** localhost, una IP privada o un nombre sin dominio: una dirección que solo existe dentro del servidor que la armó. */
    private static function internalHost(string $host): bool
    {
        $host = trim($host, '[]');
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return true;
        }
        if (IpAddress::isIp($host)) {
            return ! IpAddress::isPublic($host);
        }

        return ! str_contains($host, '.');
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

    /** El MIME por la extensión del nombre o de la ruta (`foto.jpg`, `nota.ogg`), solo para elegir la burbuja. */
    private static function mimeFromName(string $name): ?string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return self::EXTENSIONS[$extension] ?? null;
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
