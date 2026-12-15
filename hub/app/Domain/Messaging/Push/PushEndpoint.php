<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push;

use App\Ingest\Enrichment\DeviceDetector;

/**
 * Lo que se revisa de una suscripción de push web antes de guardarla y otra vez antes de llamar al servicio de push
 * (0.57.0): el endpoint solo **https** y en un host de `HOSTS` (protección contra SSRF: el hub solo llama a los
 * servicios de push de los navegadores), las llaves en base64url con su largo, el HMAC del endpoint y la familia del
 * navegador y del sistema (el user agent no se guarda).
 */
final class PushEndpoint
{
    /** Los servicios de push de Chrome/Edge/Opera/Samsung (FCM), Firefox, Edge en Windows y Safari. */
    public const HOSTS = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', '*.notify.windows.com', 'web.push.apple.com', '*.push.apple.com'];

    public const MAX_LENGTH = 2048;

    /** Bytes de la llave pública del navegador (P-256 sin comprimir) y del secreto de autenticación (RFC 8291). */
    public const P256DH_BYTES = 65;

    public const AUTH_BYTES = 16;

    public static function allowed(mixed $endpoint): bool
    {
        if (! is_string($endpoint) || $endpoint === '' || strlen($endpoint) > self::MAX_LENGTH || preg_match('/[\s\x00-\x1F\x7F]/', $endpoint) === 1) {
            return false;
        }
        $parts = parse_url($endpoint);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || ! isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            return false;
        }
        $host = rtrim(strtolower((string) $parts['host']), '.');
        foreach (self::HOSTS as $allowed) {
            if (str_starts_with($allowed, '*.')) {
                $suffix = substr($allowed, 1);
                if (str_ends_with($host, $suffix) && strlen($host) > strlen($suffix) && preg_match('/^[a-z0-9.-]+$/', $host) === 1) {
                    return true;
                }
            } elseif ($host === $allowed) {
                return true;
            }
        }

        return false;
    }

    /** HMAC del endpoint (único por sitio): encuentra la suscripción sin descifrar ni guardar el endpoint en claro. */
    public static function hash(string $endpoint): string
    {
        return hash_hmac('sha256', $endpoint, hash_hmac('sha256', 'igr-push:endpoint', (string) config('app.key')));
    }

    /** ¿Es base64url (con o sin relleno) de exactamente `$bytes` bytes? La de 65 bytes además empieza con 0x04. */
    public static function validKey(mixed $value, int $bytes): bool
    {
        if (! is_string($value) || $value === '' || strlen($value) > 128 || preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $value) !== 1) {
            return false;
        }
        $raw = base64_decode(strtr(rtrim($value, '='), '-_', '+/'), true);

        return $raw !== false && strlen($raw) === $bytes && ($bytes !== self::P256DH_BYTES || $raw[0] === "\x04");
    }

    /**
     * La familia del navegador y del sistema (0.57.0): lo único que se guarda del user agent.
     *
     * @return array{browser: string, platform: string}
     */
    public static function device(?string $userAgent): array
    {
        $detected = (new DeviceDetector)->detect($userAgent);
        $browser = match ($detected['browser']) {
            'Edge' => 'edge',
            'Opera' => 'opera',
            'Samsung Internet' => 'samsung',
            'Firefox' => 'firefox',
            'Chrome' => 'chrome',
            default => 'other',
        };
        $platform = match ($detected['os']) {
            'Android' => 'android',
            'Windows' => 'windows',
            'macOS' => 'mac',
            'Linux', 'ChromeOS' => 'linux',
            default => 'other',
        };

        return ['browser' => $browser, 'platform' => $platform];
    }
}
