<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

/**
 * Las páginas de un sitio y de dónde salieron; si no hay, qué pasó en cada dirección que se probó (0.85.0): «no encontramos» no le
 * dice a nadie qué hacer, «tu web no nos dejó entrar» sí.
 *
 * `detail`: el otro dominio que nombra el mapa (`other_domain`) o el firewall que nos bloqueó (`blocked`), si se sabe.
 *
 * @phpstan-type Attempt array{url: string, kind: string, reason: string, status: int|null, detail: string|null}
 */
final class SitePages
{
    public const MAP = 'sitemap';

    public const WORDPRESS = 'wordpress';

    /** El motivo que se dice cuando hay varios: primero el que se puede resolver. */
    private const FIRST = ['unsafe_url', 'blocked', 'login', 'timeout', 'unreachable', 'other_domain', 'server_error', 'too_large', 'not_sitemap', 'empty', 'not_found'];

    /**
     * @param  list<array{url: string, title: string}>  $pages
     * @param  list<Attempt>  $tried
     * @param  string|null  $foundIn  el mapa o la lista de WordPress de donde salieron
     * @param  string|null  $seenFrom  la IP con la que nos vio llegar, si un firewall no nos dejó entrar
     * @param  bool  $more  hay más páginas de las que caben en la lista
     */
    public function __construct(
        public readonly string $site,
        public readonly array $pages,
        public readonly array $tried,
        public readonly ?string $via = null,
        public readonly ?string $foundIn = null,
        public readonly ?string $seenFrom = null,
        public readonly bool $more = false,
    ) {}

    /** El dominio, como lo lee una persona. */
    public function host(): string
    {
        return SiteSearch::bareHost((string) parse_url($this->site, PHP_URL_HOST));
    }

    /**
     * Lo que hay que decir si no se encontró nada. La lista de WordPress es el último intento: que esté cerrada no explica por qué no
     * hay mapa, así que solo cuenta si no se probó nada más.
     *
     * @return Attempt|null
     */
    public function problem(): ?array
    {
        if ($this->pages !== []) {
            return null;
        }
        $maps = array_values(array_filter($this->tried, fn (array $a): bool => $a['kind'] === self::MAP));
        $all = $maps !== [] ? $maps : $this->tried;
        usort($all, fn (array $a, array $b): int => self::order($a['reason']) <=> self::order($b['reason']));

        return $all[0] ?? null;
    }

    private static function order(string $reason): int
    {
        $at = array_search($reason, self::FIRST, true);

        return $at === false ? count(self::FIRST) : $at;
    }
}
