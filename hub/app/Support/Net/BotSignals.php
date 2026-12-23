<?php

declare(strict_types=1);

namespace App\Support\Net;

use Illuminate\Http\Request;

/**
 * Señales baratas de un robot en lo público (0.67.0, auditoría B2, B6 y B7), sin molestar a las personas: ninguna la
 * produce un navegador de verdad.
 *
 * - `automated`: sin user agent o con el de una herramienta (curl, Python, Go, un navegador sin pantalla, un rastreador).
 * - `crossSite`: el `Origin` no es de los dominios del sitio. Un navegador no puede falsificarlo: así un script en otra
 *   página no usa los navegadores de sus visitantes para llenar el chat o los formularios de una tienda.
 * - `trapped`: el campo trampa (`website`), que una persona no ve y un robot llena.
 * - `tooFast`: el formulario se envió antes de `igr-public.forms.min_seconds` desde que se pintó.
 */
final class BotSignals
{
    private const AUTOMATED = '/curl|wget|python|go-http|java\/|okhttp|libwww|httpie|scrapy|aiohttp|axios\/|node-fetch|undici|postman|insomnia'
        .'|headless|phantomjs|puppeteer|playwright|selenium|\bbot\b|bot\/|spider|crawler/i';

    public static function automated(Request $request): bool
    {
        $ua = trim((string) $request->userAgent());

        return $ua === '' || preg_match(self::AUTOMATED, mb_substr($ua, 0, 512)) === 1;
    }

    /** @param  list<string>|array<int, string>|null  $domains */
    public static function crossSite(Request $request, ?array $domains): bool
    {
        $host = parse_url((string) $request->header('Origin'), PHP_URL_HOST);

        return ! is_string($host) || ! in_array(strtolower($host), array_map('strtolower', array_values((array) $domains)), true);
    }

    /** @param  array<string, mixed>|null  $body */
    public static function trapped(?array $body, string $field = 'website'): bool
    {
        $value = $body[$field] ?? null;

        return is_string($value) && trim($value) !== '';
    }

    /** @param  int|null  $renderedAt  segundos Unix en que se pintó el formulario */
    public static function tooFast(?int $renderedAt, ?int $now = null): bool
    {
        return $renderedAt !== null && ($now ?? time()) - $renderedAt < max(0, (int) config('igr-public.forms.min_seconds', 2));
    }

    /** El aviso de un formulario que vuelve por `tooFast` (0.84.0): puede ser una persona con los datos ya puestos por el navegador. */
    public static function tooFastNotice(): string
    {
        return (string) __('Tus datos llegaron demasiado rápido y no se guardaron. Revísalos y envíalos otra vez.');
    }
}
