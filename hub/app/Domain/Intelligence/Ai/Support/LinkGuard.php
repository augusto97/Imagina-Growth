<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use Illuminate\Support\Facades\DB;

/**
 * **El** revisor de enlaces de lo que escribe la IA (0.67.0, seguridad E2 y E3): «la IA no inventa números» vale también
 * para las direcciones. Un texto de la IA solo puede llevar:
 *
 * - enlaces a los dominios del negocio (`ownHosts`: los sitios conectados con sus dominios, los dominios propios del
 *   espacio de trabajo y los de la plataforma), con cualquier ruta;
 * - o enlaces que estén **tal cual** en los hechos permitidos (lo que devolvieron las herramientas, la ficha y las
 *   indicaciones del dueño, el texto de la publicación). Lo que escribe un cliente o quien comenta **no** es un hecho
 *   permitido: «confírmame el precio de https://promo-falsa.co» no vuelve esa dirección un enlace del negocio.
 *
 * Cuenta como enlace lo que el celular convierte en uno: `https://…`, `www.…` y un dominio suelto con una terminación
 * conocida (`pago-rapido.xyz/pagar`). Nunca se escribe el texto en el log.
 */
final class LinkGuard
{
    private const STOP = '[^\s<>"\'«»“”‘’\[\]{}|\\\\^`]';

    /** Terminaciones de un dominio suelto (sin `https://` ni `www.`) que el celular vuelve enlace. */
    private const BARE_TLDS = [
        'com', 'net', 'org', 'info', 'biz', 'co', 'io', 'app', 'dev', 'me', 'us', 'tv', 'cc', 'ly', 'ws', 'pro', 'xyz', 'top',
        'site', 'online', 'store', 'shop', 'club', 'link', 'click', 'live', 'page', 'website', 'space', 'fun', 'icu', 'vip',
        'buzz', 'cloud', 'host', 'tech', 'blog', 'news', 'email', 'digital', 'market', 'sale', 'deals', 'world', 'today',
        'mobi', 'name', 'lat', 'la', 'mx', 've', 'ar', 'cl', 'pe', 'ec', 'uy', 'py', 'bo', 'gt', 'hn', 'sv', 'ni', 'cr', 'pa',
        'do', 'pr', 'cu', 'es', 'br', 'eu', 'uk', 'de', 'fr', 'it', 'pt', 'nl', 'ru', 'cn', 'in', 'tk', 'ml', 'ga', 'cf', 'gq',
        'pw', 'bid', 'win', 'loan', 'work', 'bet', 'gl', 'gd', 'gg', 'to', 'ai', 'so', 'sh', 'im', 'ms', 'fm', 'st', 'nu',
    ];

    /**
     * Los enlaces del texto, sin signos de puntuación pegados al final.
     *
     * @return list<string>
     */
    public static function links(string $text): array
    {
        $tlds = implode('|', self::BARE_TLDS);
        $stop = self::STOP;
        $pattern = '~(?:https?://|www\.)'.$stop.'+'
            .'|(?<![\w@.\-/])(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:'.$tlds.')(?![\w@-])(?:[/?#]'.$stop.'*)?~iu';
        if (preg_match_all($pattern, $text, $m) === false) {
            return [];
        }
        $out = [];
        foreach ($m[0] as $link) {
            $link = rtrim($link, '.,;:!?)»”\'"');
            if ($link !== '' && ! in_array($link, $out, true)) {
                $out[] = $link;
            }
        }

        return $out;
    }

    /**
     * Los enlaces del texto que no son del negocio ni están en los hechos.
     *
     * @param  array<array-key, mixed>  $facts  textos o arreglos (se recorren todas sus hojas de texto)
     * @param  list<string>  $ownHosts
     * @return list<string>
     */
    public static function unknown(string $text, array $facts, array $ownHosts): array
    {
        $links = self::links($text);
        if ($links === []) {
            return [];
        }
        $known = [];
        array_walk_recursive($facts, function (mixed $value) use (&$known): void {
            if (is_string($value) && $value !== '') {
                foreach (self::links($value) as $link) {
                    $known[self::key($link)] = true;
                }
            }
        });
        $own = array_values(array_filter(array_map(fn (string $h) => self::bareHost($h), $ownHosts), fn (string $h) => $h !== ''));

        return array_values(array_filter($links, function (string $link) use ($known, $own): bool {
            $host = self::host($link);
            foreach ($own as $domain) {
                if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                    return false;
                }
            }

            return ! isset($known[self::key($link)]);
        }));
    }

    /**
     * El texto sin esos enlaces (y sin los espacios dobles que dejan).
     *
     * @param  list<string>  $links
     */
    public static function strip(string $text, array $links): string
    {
        foreach ($links as $link) {
            $text = str_replace($link, '', $text);
        }
        $text = (string) preg_replace('/[ \t]{2,}/u', ' ', $text);
        $text = (string) preg_replace('/[ \t]+([.,;:!?])/u', '$1', $text);

        return trim((string) preg_replace("/[ \t]+\n/u", "\n", $text));
    }

    /**
     * Los dominios del negocio: sus sitios conectados (con sus otros dominios), los dominios propios del espacio de
     * trabajo y los de la plataforma (el panel y los enlaces rastreados).
     *
     * @return list<string>
     */
    public static function ownHosts(?string $workspaceId): array
    {
        $hosts = [
            (string) parse_url((string) config('app.url'), PHP_URL_HOST),
            (string) parse_url((string) config('igr-messaging.links_url'), PHP_URL_HOST),
        ];
        if ($workspaceId !== null && $workspaceId !== '') {
            foreach (DB::table('sites')->where('workspace_id', $workspaceId)->get(['host', 'domains']) as $site) {
                $hosts[] = (string) $site->host;
                $domains = is_string($site->domains) ? json_decode($site->domains, true) : null;
                foreach (is_array($domains) ? $domains : [] as $domain) {
                    if (is_string($domain)) {
                        $hosts[] = $domain;
                    }
                }
            }
            foreach (DB::table('custom_domains')->where('workspace_id', $workspaceId)->whereNotNull('verified_at')->pluck('host') as $host) {
                $hosts[] = (string) $host;
            }
        }

        return array_values(array_unique(array_filter(array_map(fn (string $h) => self::bareHost($h), $hosts), fn (string $h) => $h !== '')));
    }

    /** El host del enlace en minúsculas, sin `www.` ni el punto final. */
    public static function host(string $link): string
    {
        $url = preg_match('~^https?://~i', $link) === 1 ? $link : 'https://'.$link;

        return self::bareHost((string) parse_url($url, PHP_URL_HOST));
    }

    /** Para comparar: sin el esquema, sin `www.`, el host en minúsculas y sin la barra final. */
    private static function key(string $link): string
    {
        $rest = (string) preg_replace('~^https?://~i', '', $link);
        $cut = strcspn($rest, '/?#');

        return self::bareHost(substr($rest, 0, $cut)).rtrim(substr($rest, $cut), '/');
    }

    private static function bareHost(string $host): string
    {
        $host = rtrim(strtolower(trim($host)), '.');
        // Un dominio guardado con su esquema o su ruta («https://tienda.co/»): solo el host.
        if (str_contains($host, '/')) {
            $host = (string) parse_url(str_contains($host, '://') ? $host : 'https://'.$host, PHP_URL_HOST);
        }
        $host = (string) preg_replace('/:\d+$/', '', $host);

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
