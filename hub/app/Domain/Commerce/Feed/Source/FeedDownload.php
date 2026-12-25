<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Source;

use App\Domain\Commerce\Feed\FeedProblem;
use App\Domain\Commerce\Feed\Reader\PlainFile;
use App\Domain\Knowledge\Support\WebFetcher;
use App\Support\Net\FirewallBlock;
use App\Support\Net\ResponseCap;
use App\Support\Net\ResponseTooLarge;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Baja el archivo de productos a disco (0.95.0): solo de direcciones públicas, revisando cada redirección otra vez, con tope de tamaño mientras llega
 * y sin tenerlo en memoria. Si el servidor dice que no cambió, no lo baja. Los errores salen como `FeedProblem`, sin la causa: el mensaje de curl
 * repite la dirección, que puede traer una clave.
 */
final class FeedDownload
{
    public const USER_AGENT = 'Mozilla/5.0 (compatible; ImaginaGrowth-Products/1.0)';

    private const MAX_REDIRECTS = 4;

    /** Segundos para bajarlo: 100 MB con una conexión normal. */
    private const TIMEOUT = 300;

    /** Veces que se espera a una tienda que pide ir más despacio, y lo más que se espera cada vez. */
    private const PATIENCE = 3;

    private const LONGEST_WAIT = 30;

    /** Una página de error más grande que esto no se lee para saber quién la mandó. */
    private const READABLE = 2 * 1024 * 1024;

    /**
     * @param  float  $until  hasta cuándo se espera en total (`microtime(true)`)
     * @return array{same: bool, etag: string|null, modified: string|null}
     *
     * @throws FeedProblem
     */
    public function to(string $path, string $url, float $until, ?string $etag = null, ?string $modified = null): array
    {
        [$current, $auth] = FeedUrl::split(trim($url));
        if (preg_match('#^https?://#i', $current) !== 1) {
            throw new FeedProblem('invalid_url');
        }
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = $this->get($current, $path, $until, $auth, array_filter(['If-None-Match' => $etag, 'If-Modified-Since' => $modified]));
            if ($response->redirect() && ($location = trim((string) $response->header('Location'))) !== '') {
                $next = WebFetcher::resolve($current, $location);
                $auth = parse_url($next, PHP_URL_HOST) === parse_url($current, PHP_URL_HOST) ? $auth : null;
                $current = $next;

                continue;
            }
            if ($response->status() === 304) {
                return ['same' => true, 'etag' => $etag, 'modified' => $modified];
            }
            $this->check($response, $path);

            return ['same' => false, 'etag' => self::header($response, 'ETag', 255), 'modified' => self::header($response, 'Last-Modified', 64)];
        }

        throw new FeedProblem('http_error');
    }

    /**
     * @param  array{0: string, 1: string}|null  $auth
     * @param  array<string, string>  $headers
     */
    private function get(string $url, string $path, float $until, ?array $auth, array $headers): Response
    {
        for ($try = 1; ; $try++) {
            $wait = min(self::TIMEOUT, (int) floor($until - microtime(true)));
            if ($wait < 1) {
                throw new FeedProblem('timeout');
            }
            try {
                // `ResponseCap::apply` descomprime en memoria: aquí el cuerpo va directo a disco y lo abre `PlainFile`, con su tope.
                $request = Http::withOptions(['sink' => $path] + SafeHttp::options($url, false) + ResponseCap::options(PlainFile::MAX_BYTES))->withoutRedirecting()
                    ->timeout($wait)->connectTimeout(min(10, $wait))->withHeaders(['Accept' => 'application/xml, text/xml, application/atom+xml, text/csv, text/plain, */*;q=0.5', 'User-Agent' => self::USER_AGENT] + $headers);
                $response = ($auth === null ? $request : $request->withBasicAuth(...$auth))->get($url);
            } catch (UnsafeUrl $e) {
                throw new FeedProblem(match ($e->reason) {
                    'invalid_url' => 'invalid_url',
                    'dns_unresolved' => 'unreachable',
                    default => 'unsafe_url',
                });
            } catch (Throwable $e) {
                throw new FeedProblem(match (true) {
                    $e instanceof ResponseTooLarge, ResponseTooLarge::in($e) => 'too_big',
                    $e instanceof ConnectionException && preg_match('/cURL error (6|7|35|51|60):/i', $e->getMessage()) !== 1 => 'timeout',
                    default => 'unreachable',
                });
            }
            $slow = $response->status() === 429;
            if ($try >= self::PATIENCE || ! ($slow || ($response->serverError() && $try === 1))) {
                return $response;
            }
            $asked = (int) $response->header('Retry-After');
            Sleep::for(min(self::LONGEST_WAIT, max(2, $asked)))->seconds();
        }
    }

    private function check(Response $response, string $path): void
    {
        $start = ltrim((string) file_get_contents($path, false, null, 0, 512));
        $page = preg_match('/^(?:<!--.*?-->\s*)?<(?:!doctype\s+html|html)\b/is', $start) === 1;
        if (! $response->successful() || $page) {
            $block = (int) filesize($path) <= self::READABLE ? FirewallBlock::in($response) : null;
            if ($block !== null) {
                throw new FeedProblem('blocked', ['firewall' => $block->firewall, 'ip' => $block->ip, 'status' => $response->status()]);
            }
        }
        if (! $response->successful()) {
            throw match ($response->status()) {
                401, 407 => new FeedProblem('login'),
                404, 410 => new FeedProblem('not_found'),
                default => new FeedProblem('http_error', ['status' => $response->status()]),
            };
        }
        if ($page) {
            throw new FeedProblem('page');
        }
    }

    private static function header(Response $response, string $name, int $max): ?string
    {
        $value = trim((string) $response->header($name));

        return $value !== '' && strlen($value) <= $max ? $value : null;
    }
}
