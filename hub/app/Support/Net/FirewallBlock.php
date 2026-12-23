<?php

declare(strict_types=1);

namespace App\Support\Net;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Respondió un firewall y no el sitio (0.85.0): cuál fue, si lo dice, y con qué IP llegamos, para explicarle a la persona qué
 * permitir. Lo usan quien lee una web (`WebFetcher`) y quien le da una orden a un sitio conectado (`SendSiteCommand`).
 */
final class FirewallBlock
{
    /** La IP de este servidor, la misma para todos los negocios: la que se le dice a la persona que permita. */
    private const SEEN_FROM = 'igr:web:seen-from';

    /** Las páginas que muestran los firewalls en vez de la que se pidió, por su título. */
    private const CHALLENGE = '~<title>\s*(just a moment|one moment, please|attention required|un momento|access denied|robot challenge screen)~i';

    private function __construct(public readonly ?string $firewall, public readonly ?string $ip) {}

    /**
     * 403, 406 y 429 siempre; un 503 solo si lo firma uno (Wordfence y Cloudflare lo usan, y también un sitio en mantenimiento), y
     * cualquier respuesta con la página de «espera un momento». Null si respondió el sitio.
     */
    public static function in(Response $response): ?self
    {
        $body = $response->body();
        $start = substr($body, 0, 8192);
        $blocked = in_array($response->status(), [403, 406, 429], true)
            || (string) $response->header('cf-mitigated') !== ''
            || preg_match(self::CHALLENGE, $start) === 1
            || str_contains($start, '/.well-known/sgcaptcha/')
            || ($response->status() === 503 && stripos($body, 'wordfence') !== false);

        return $blocked ? new self(self::which($response, $body), self::seenFrom($response)) : null;
    }

    /** La última IP con la que nos bloqueó un sitio: para explicar cómo permitirla después, sin volver a llamarlo. */
    public static function lastSeenFrom(): ?string
    {
        $ip = Cache::get(self::SEEN_FROM);

        return is_string($ip) ? $ip : null;
    }

    /** Cuál fue, si lo dice: los pasos para permitirnos son distintos en cada uno. */
    private static function which(Response $response, string $body): ?string
    {
        return match (true) {
            stripos($body, 'wordfence') !== false => 'wordfence',
            (string) $response->header('cf-mitigated') !== '', str_contains($body, 'cf-error-details'), str_contains($body, '/cdn-cgi/challenge-platform/') => 'cloudflare',
            default => null,
        };
    }

    /** La IP pública con la que nos vio llegar el sitio: la que hay que permitir. Null detrás de una red privada. */
    private static function seenFrom(Response $response): ?string
    {
        $ip = $response->handlerStats()['local_ip'] ?? null;
        if (! is_string($ip) || ! IpAddress::isIp($ip) || ! IpAddress::isPublic($ip)) {
            return null;
        }
        Cache::put(self::SEEN_FROM, $ip, now()->addDays(30));

        return $ip;
    }
}
