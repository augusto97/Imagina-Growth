<?php

declare(strict_types=1);

namespace App\Support\Net;

use Illuminate\Http\Request;

/**
 * **La** clave de una IP para los límites de tasa (0.67.0, auditoría de seguridad B5).
 *
 * Una IPv6 cuenta por su red /64: un mismo equipo o proveedor reparte millones de direcciones de esa red y, con la
 * dirección completa, un bot esquivaba cualquier tope cambiando los últimos bloques. Una IPv4 cuenta tal cual. La clave
 * nunca lleva la IP en claro (principio 9 de CLAUDE.md): es un HMAC con una clave derivada de `APP_KEY`.
 *
 * `$request->ip()` ya es la IP del visitante: Caddy solo acepta `CF-Connecting-IP` desde los rangos de Cloudflare y
 * Laravel solo cree en `X-Forwarded-For` de `IGR_TRUSTED_PROXIES` (hub/CLAUDE.md §5).
 */
final class ClientIp
{
    /** La red que cuenta: la IPv4 completa o el prefijo /64 de una IPv6 (`2001:db8:1:2::/64`). */
    public static function network(?string $ip): string
    {
        $ip = trim((string) $ip);
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return 'unknown';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $ip;
        }
        $packed = inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return 'unknown';
        }
        // IPv4 dentro de IPv6 (::ffff:1.2.3.4): cuenta como la IPv4.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /** La clave para un límite: HMAC de la red, corto y sin la IP en claro. */
    public static function key(Request|string|null $request): string
    {
        $ip = $request instanceof Request ? $request->ip() : $request;

        return 'ip:'.substr(hash_hmac('sha256', self::network($ip), self::secret()), 0, 32);
    }

    private static function secret(): string
    {
        return hash_hmac('sha256', 'igr-client-ip', (string) config('app.key'));
    }
}
