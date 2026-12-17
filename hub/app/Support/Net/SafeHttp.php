<?php

declare(strict_types=1);

namespace App\Support\Net;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Cliente HTTP para URL que eligen los clientes (S5): revisa la URL, resuelve el DNS en ese momento, conecta a la IP
 * revisada (CURLOPT_RESOLVE, sin volver a resolver), no sigue redirecciones y solo habla HTTP o HTTPS.
 *
 * Desde la 0.67.0 (seguridad E4) toda respuesta tiene un tope real de bytes (`ResponseCap`): el de cada uso
 * (`$maxBytes`) o `igr.outbound.max_response_mb`. Pasado el tope, la descarga se corta y sale `ResponseTooLarge`
 * (mensaje `too_large`, dentro de la excepción de la petición).
 *
 * Uso: `SafeHttp::for($url)->timeout(5)->post($url, …)`. Lanza UnsafeUrl antes de conectar.
 */
final class SafeHttp
{
    public static function for(string $url, bool $httpsOnly = true, ?int $maxBytes = null): PendingRequest
    {
        return ResponseCap::apply(Http::withOptions(self::options($url, $httpsOnly))->withoutRedirecting(), $maxBytes ?? ResponseCap::defaultBytes());
    }

    /**
     * Opciones de Guzzle para conectar sin riesgo a la URL (también las usan las pruebas).
     *
     * @return array<string, mixed>
     */
    public static function options(string $url, bool $httpsOnly = true): array
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'])) {
            throw new UnsafeUrl('invalid_url');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrl('invalid_url');
        }
        if ($httpsOnly && $scheme !== 'https' && ! SafeUrl::allowsPrivate()) {
            throw new UnsafeUrl('https_required');
        }
        $pinned = SafeUrl::pin((string) $parts['host'], SafeUrl::port($parts));
        $curl = [];
        if (($resolve = $pinned->curlResolves()) !== []) {
            // Una entrada por cada forma del host en la URL (con o sin el punto final): curl nunca vuelve al DNS (E6).
            $curl[CURLOPT_RESOLVE] = $resolve;
        }

        // Guzzle 8 rechaza CURLOPT_PROTOCOLS en «curl» (choca con su manejo): los protocolos van en su opción `protocols`.
        return ['allow_redirects' => false, 'protocols' => ['http', 'https'], 'curl' => $curl];
    }
}
