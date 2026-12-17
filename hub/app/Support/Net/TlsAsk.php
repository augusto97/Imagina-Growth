<?php

declare(strict_types=1);

namespace App\Support\Net;

use App\Domain\Agency\Domains\CustomDomains;
use App\Domain\Agency\Models\CustomDomain;
use App\Domain\Sites\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * La respuesta al «ask» de Caddy antes de emitir un certificado bajo demanda (0.67.0, auditoría F4): ¿el dominio es el
 * de seguimiento de un sitio conectado o un dominio propio verificado (M22)?
 *
 * Cada nombre nuevo en el TLS (SNI) llega aquí, así que la respuesta tiene que ser barata: dos consultas por índice
 * (`sites.tracking_domain` y `custom_domains.host`) y los «no» se recuerdan un minuto (un mismo nombre al azar no vuelve
 * a la base). Solo se guardan `igr.tls_ask.miss_cache_per_minute` «no» por minuto: con nombres al azar sin fin, nadie
 * llena la caché con sus claves. Los «sí» nunca se guardan: un dominio que se borra deja de servirse enseguida.
 */
final class TlsAsk
{
    public const MISS_TTL = 60;

    private const MISS_LIMITER = 'igr-tls-ask-misses';

    public static function allows(string $domain): bool
    {
        $host = CustomDomains::normalize($domain);
        if ($host === null) {
            return false;
        }
        if (Cache::has(self::missKey($host))) {
            return false;
        }
        $known = Site::withoutWorkspaceScope()
            ->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])
            ->where('tracking_domain', $host)
            ->exists()
            || CustomDomain::query()->where('host', $host)->where('status', 'verified')->exists();
        if (! $known) {
            $cap = max(0, (int) config('igr.tls_ask.miss_cache_per_minute', 600));
            if (RateLimiter::attempt(self::MISS_LIMITER, $cap, static fn (): bool => true, 60)) {
                Cache::put(self::missKey($host), true, self::MISS_TTL);
            }
        }

        return $known;
    }

    /** Un dominio que se acaba de verificar no espera a que venza el «no» guardado. */
    public static function forget(string $domain): void
    {
        $host = CustomDomains::normalize($domain);
        if ($host !== null) {
            Cache::forget(self::missKey($host));
        }
    }

    private static function missKey(string $host): string
    {
        return 'igr:tls-ask:miss:'.hash('sha256', $host);
    }
}
