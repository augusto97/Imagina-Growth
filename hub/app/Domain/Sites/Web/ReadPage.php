<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Knowledge\Support\WebFetcher;
use App\Support\Net\FirewallBlock;
use App\Support\Net\ResponseTooLarge;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Abre una página de la web de un negocio para reconocerla o buscar la línea de código (0.95.0). Con `SafeHttp`: solo direcciones públicas, con tope
 * de tamaño y de tiempo. Sigue hasta cuatro redirecciones y revisa cada una; nunca llega a una red social ni a un servidor interno. No lanza nada:
 * lo que salga mal va en `WebPage::$reason`.
 */
final class ReadPage
{
    public const USER_AGENT = 'Mozilla/5.0 (compatible; ImaginaGrowth-Web/1.0)';

    private const MAX_REDIRECTS = 4;

    private const MAX_BYTES = 3 * 1024 * 1024;

    private const SECONDS = 8;

    /** @param  float|null  $until  hasta cuándo se espera en total (`microtime(true)`) */
    public function get(string $url, ?float $until = null): WebPage
    {
        $until ??= microtime(true) + self::SECONDS;
        $current = $url;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $wait = min(self::SECONDS, (int) ceil($until - microtime(true)));
            if ($wait < 1) {
                return new WebPage($current, WebPage::TIMEOUT);
            }
            try {
                $response = SafeHttp::for($current, false, self::MAX_BYTES)->timeout($wait)->connectTimeout(min(5, $wait))
                    ->withHeaders(['Accept' => 'text/html,application/xhtml+xml', 'Accept-Language' => 'es', 'User-Agent' => self::USER_AGENT])->get($current);
            } catch (UnsafeUrl $e) {
                return new WebPage($current, $e->reason === 'dns_unresolved' ? WebPage::NOT_FOUND : WebPage::UNREACHABLE);
            } catch (ResponseTooLarge) {
                return new WebPage($current, WebPage::TOO_LARGE);
            } catch (ConnectionException $e) {
                return new WebPage($current, match (true) {
                    ResponseTooLarge::in($e) => WebPage::TOO_LARGE,
                    preg_match('/cURL error 6:/i', $e->getMessage()) === 1 => WebPage::NOT_FOUND,
                    preg_match('/cURL error 28:/i', $e->getMessage()) === 1 => WebPage::TIMEOUT,
                    default => WebPage::UNREACHABLE,
                });
            }
            $location = $response->redirect() ? trim((string) $response->header('Location')) : '';
            if ($location === '') {
                return $this->read($current, $response);
            }
            $current = WebFetcher::resolve($current, $location);
            if (WebAddress::read($current)->problem !== null) {
                return new WebPage($current, WebPage::ELSEWHERE, $response->status());
            }
        }

        return new WebPage($current, WebPage::HTTP_ERROR);
    }

    private function read(string $url, Response $response): WebPage
    {
        $block = FirewallBlock::in($response);
        if ($block !== null) {
            return new WebPage($url, WebPage::BLOCKED, $response->status(), firewall: $block->firewall, ip: $block->ip);
        }
        $headers = array_map(fn (array $values): string => implode(', ', $values), array_change_key_case($response->headers()));
        $html = $response->body();

        return new WebPage($url, match (true) {
            $response->status() === 401, RecognizeWeb::asksPassword($html) => WebPage::PASSWORD,
            ! $response->successful() => WebPage::HTTP_ERROR,
            default => null,
        }, $response->status(), $html, $headers);
    }
}
