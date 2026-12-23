<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Support\Net\IpAddress;
use App\Support\Net\ResponseTooLarge;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Baja una página o un sitemap del cliente con `SafeHttp` (§13 de hub/CLAUDE.md: solo IP públicas, sin DNS rebinding).
 * `SafeHttp` no sigue redirecciones; aquí se siguen hasta 4, **revisando cada destino** otra vez. Tope de tamaño y de
 * tiempo de `igr-ai.knowledge`: el de tamaño corta la descarga mientras llega (0.67.0, `ResponseCap`), no después de
 * bajarla entera. Los errores salen como `KnowledgeFailure` con el motivo para la persona; un firewall que no nos deja entrar
 * (`blocked`) no es lo mismo que una página que no existe (0.85.0).
 */
final class WebFetcher
{
    public const USER_AGENT = 'Mozilla/5.0 (compatible; ImaginaGrowth-Knowledge/1.0)';

    private const MAX_REDIRECTS = 4;

    /** La IP de este servidor, la misma para todos los negocios: la que se le dice a la persona que permita. */
    private const SEEN_FROM = 'igr:web:seen-from';

    /** Las páginas que muestran los firewalls en vez de la que se pidió, por su título. */
    private const CHALLENGE = '~<title>\s*(just a moment|one moment, please|attention required|un momento|access denied|robot challenge screen)~i';

    /**
     * @param  int|null  $timeout  segundos para cada petición (null = `igr-ai.knowledge.web_timeout`)
     * @param  float|null  $until  hasta cuándo se espera en total, con las redirecciones (`microtime(true)`)
     * @return array{body: string, url: string, type: string}
     */
    public function get(string $url, string $accept = 'text/html,application/xhtml+xml', ?int $timeout = null, ?float $until = null): array
    {
        $current = trim($url);
        if (preg_match('#^https?://#i', $current) !== 1) {
            throw new KnowledgeFailure('invalid_url');
        }
        $timeout ??= (int) config('igr-ai.knowledge.web_timeout', 10);
        $max = (int) config('igr-ai.knowledge.web_max_bytes', 3 * 1024 * 1024);
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $wait = $until === null ? $timeout : min($timeout, (int) floor($until - microtime(true)));
            if ($wait < 1) {
                throw new KnowledgeFailure('timeout');
            }
            try {
                $response = SafeHttp::for($current, false, $max)->timeout($wait)->connectTimeout(min(5, $wait))
                    ->withHeaders(['Accept' => $accept, 'User-Agent' => self::USER_AGENT])->get($current);
            } catch (UnsafeUrl $e) {
                throw new KnowledgeFailure(match ($e->reason) {
                    'invalid_url' => 'invalid_url',
                    'dns_unresolved' => 'unreachable',
                    default => 'unsafe_url',
                });
            } catch (ResponseTooLarge) {
                throw new KnowledgeFailure('too_large');
            } catch (ConnectionException $e) {
                throw new KnowledgeFailure(match (true) {
                    ResponseTooLarge::in($e) => 'too_large',
                    preg_match('/cURL error (6|7|35|51|60):/i', $e->getMessage()) === 1 => 'unreachable',
                    default => 'timeout',
                });
            }
            if ($response->redirect() && ($location = trim((string) $response->header('Location'))) !== '') {
                $current = self::resolve($current, $location);

                continue;
            }
            $body = $response->body();
            if (self::blocked($response, $body)) {
                throw new KnowledgeFailure('blocked', $response->status(), self::firewall($response, $body), self::seenFrom($response));
            }
            if (! $response->successful()) {
                throw new KnowledgeFailure('http_error', $response->status());
            }
            if (strlen($body) > $max) {
                throw new KnowledgeFailure('too_large');
            }

            return ['body' => $body, 'url' => $current, 'type' => strtolower((string) $response->header('Content-Type'))];
        }

        throw new KnowledgeFailure('http_error');
    }

    /**
     * ¿Respondió un firewall y no el sitio? 403, 406 y 429 siempre; un 503 solo si lo firma uno (Wordfence y Cloudflare lo usan, y
     * también un sitio en mantenimiento), y cualquier respuesta con la página de «espera un momento».
     */
    private static function blocked(Response $response, string $body): bool
    {
        $start = substr($body, 0, 8192);

        return in_array($response->status(), [403, 406, 429], true)
            || (string) $response->header('cf-mitigated') !== ''
            || preg_match(self::CHALLENGE, $start) === 1
            || str_contains($start, '/.well-known/sgcaptcha/')
            || ($response->status() === 503 && stripos($body, 'wordfence') !== false);
    }

    /** Cuál fue, si lo dice: los pasos para permitirnos son distintos en cada uno. */
    private static function firewall(Response $response, string $body): ?string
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

    /** La última IP con la que nos bloqueó un sitio: para explicar cómo permitirla en una página que ya está en la biblioteca. */
    public static function lastSeenFrom(): ?string
    {
        $ip = Cache::get(self::SEEN_FROM);

        return is_string($ip) ? $ip : null;
    }

    /** La URL absoluta de un `Location` relativo. */
    public static function resolve(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base) ?: [];
        $scheme = ($parts['scheme'] ?? 'https');
        $origin = $scheme.'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }
        $path = (string) ($parts['path'] ?? '/');
        $dir = str_ends_with($path, '/') ? $path : (rtrim(dirname($path), '/').'/');

        return $origin.$dir.$location;
    }
}
