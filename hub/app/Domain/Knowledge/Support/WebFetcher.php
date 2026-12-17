<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Support\Net\ResponseTooLarge;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\ConnectionException;

/**
 * Baja una página o un sitemap del cliente con `SafeHttp` (§13 de hub/CLAUDE.md: solo IP públicas, sin DNS rebinding).
 * `SafeHttp` no sigue redirecciones; aquí se siguen hasta 4, **revisando cada destino** otra vez. Tope de tamaño y de
 * tiempo de `igr-ai.knowledge`: el de tamaño corta la descarga mientras llega (0.67.0, `ResponseCap`), no después de
 * bajarla entera. Los errores salen como `KnowledgeFailure` con el motivo para la persona.
 */
final class WebFetcher
{
    private const MAX_REDIRECTS = 4;

    /** @return array{body: string, url: string, type: string} */
    public function get(string $url, string $accept = 'text/html,application/xhtml+xml'): array
    {
        $current = trim($url);
        if (preg_match('#^https?://#i', $current) !== 1) {
            throw new KnowledgeFailure('invalid_url');
        }
        $timeout = (int) config('igr-ai.knowledge.web_timeout', 10);
        $max = (int) config('igr-ai.knowledge.web_max_bytes', 3 * 1024 * 1024);
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            try {
                $response = SafeHttp::for($current, false, $max)->timeout($timeout)->connectTimeout(5)
                    ->withHeaders(['Accept' => $accept, 'User-Agent' => 'ImaginaGrowth-Knowledge/1.0'])->get($current);
            } catch (UnsafeUrl $e) {
                throw new KnowledgeFailure($e->reason === 'invalid_url' ? 'invalid_url' : 'unsafe_url');
            } catch (ResponseTooLarge) {
                throw new KnowledgeFailure('too_large');
            } catch (ConnectionException $e) {
                throw new KnowledgeFailure(ResponseTooLarge::in($e) ? 'too_large' : 'timeout');
            }
            if ($response->redirect() && ($location = trim((string) $response->header('Location'))) !== '') {
                $current = self::resolve($current, $location);

                continue;
            }
            if (! $response->successful()) {
                throw new KnowledgeFailure('http_error');
            }
            $body = $response->body();
            if (strlen($body) > $max) {
                throw new KnowledgeFailure('too_large');
            }

            return ['body' => $body, 'url' => $current, 'type' => strtolower((string) $response->header('Content-Type'))];
        }

        throw new KnowledgeFailure('http_error');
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
