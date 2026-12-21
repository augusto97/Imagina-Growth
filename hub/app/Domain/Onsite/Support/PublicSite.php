<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Support;

use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Http\SiteResolver;
use App\Support\Net\PublicLimit;
use Illuminate\Http\Request;

/**
 * Lo común de los endpoints públicos de M12 (api-connector.md §8.3): el sitio por su
 * clave pública, CORS solo para los dominios del sitio y límites por IP (con hash) y
 * por `anonymous_id`.
 */
final class PublicSite
{
    public function __construct(private readonly SiteResolver $sites) {}

    /** @return array{0: Site, 1: Workspace}|null */
    public function resolve(string $publicKey): ?array
    {
        $resolved = $this->sites->byPublicKey($publicKey);
        if ($resolved === null || ! $resolved[0]->isActive()) {
            return null;
        }
        $workspace = Workspace::query()->find($resolved[0]->workspace_id);

        return $workspace === null ? null : [$resolved[0], $workspace];
    }

    /** @return array<string, string> */
    public static function cors(Request $request, Site $site): array
    {
        return self::corsFor($request, array_values((array) ($site->domains ?? [])));
    }

    /**
     * @param  list<string>  $domains  los del sitio
     * @return array<string, string>
     */
    public static function corsFor(Request $request, array $domains): array
    {
        $origin = (string) $request->header('Origin');
        $host = parse_url($origin, PHP_URL_HOST);
        $allowed = is_string($host) && in_array(strtolower($host), array_map('strtolower', $domains), true);

        return ($allowed ? ['Access-Control-Allow-Origin' => $origin] : []) + [
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type',
            'Vary' => 'Origin',
        ];
    }

    /**
     * ¿Pasó algún límite? Cuenta el intento en cada clave (la red y, si viene, el navegador). La red es la de
     * `ClientIp` (IPv6 por su /64, en HMAC: nunca la IP en claro) y el navegador, que lo elige quien llama, va acotado y
     * con hash (0.67.0, B5 y B21).
     */
    public static function tooMany(string $bucket, Request $request, ?string $anonymousId, int $perIp, int $perVisitor): bool
    {
        return self::wait($bucket, $request, $anonymousId, $perIp, $perVisitor) !== null;
    }

    /** Lo mismo que `tooMany`, con los segundos que faltan (para `Retry-After`) o null si pasó. */
    public static function wait(string $bucket, Request $request, ?string $anonymousId, int $perIp, int $perVisitor): ?int
    {
        $limits = [[PublicLimit::network('onsite-'.$bucket, $request), $perIp, 60]];
        if ($anonymousId !== null && $anonymousId !== '') {
            $limits[] = [PublicLimit::hashed('onsite-'.$bucket, $anonymousId), $perVisitor, 60];
        }

        return PublicLimit::attempt($limits);
    }

    /** País de la petición (encabezado de Cloudflare), sin guardar la IP. */
    public static function country(Request $request): ?string
    {
        $country = strtoupper((string) $request->header('CF-IPCountry'));

        return preg_match('/^[A-Z]{2}$/', $country) === 1 && ! in_array($country, ['XX', 'T1'], true) ? $country : null;
    }

    /**
     * Ciudad de la petición (0.55.0, regla por ciudad de los widgets): la cabecera `CF-IPCity` que Cloudflare agrega con
     * «Add visitor location headers» activado. Nunca se guarda; sin la cabecera, null.
     */
    public static function city(Request $request): ?string
    {
        $city = (string) $request->header('CF-IPCity');
        $city = str_contains($city, '%') ? rawurldecode($city) : $city;
        $city = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $city)), 0, 80);

        return $city !== '' && mb_check_encoding($city, 'UTF-8') ? $city : null;
    }

    /** @return array<string, mixed>|null cuerpo JSON (text/plain para sendBeacon o application/json) */
    public static function body(Request $request): ?array
    {
        $decoded = json_decode($request->getContent(), true);

        return is_array($decoded) ? $decoded : null;
    }
}
