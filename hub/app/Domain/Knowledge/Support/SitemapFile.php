<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Support\Net\Gunzip;
use App\Support\Net\ResponseTooLarge;
use SimpleXMLElement;
use Throwable;

/**
 * Lo que dice un mapa del sitio (0.85.0): las páginas, o los otros mapas si es un índice. Entiende los que un navegador muestra bien
 * aunque el archivo no esté perfecto, que en WordPress es lo normal: líneas en blanco o avisos de PHP antes del XML (los deja otro
 * plugin), un `&` sin escapar y los que vienen comprimidos (`sitemap.xml.gz`).
 */
final class SitemapFile
{
    /**
     * @param  list<string>  $maps
     * @param  list<string>  $pages
     */
    private function __construct(public readonly array $maps, public readonly array $pages) {}

    /** Null si no es un mapa: una página normal, un sitio en mantenimiento o un archivo dañado. */
    public static function read(string $body, int $maxBytes): ?self
    {
        if (Gunzip::looksLike($body)) {
            try {
                $body = (string) Gunzip::upTo($body, $maxBytes);
            } catch (ResponseTooLarge) {
                return null;
            }
        }
        // Lo de antes de la primera etiqueta del mapa no es del mapa.
        if (preg_match('~<(?:[\w-]+:)?(?:urlset|sitemapindex)\b~i', $body, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $declared = strrpos(substr($body, 0, $m[0][1]), '<?xml ');
        $body = substr($body, $declared === false ? $m[0][1] : $declared);
        if (stripos($body, '<!DOCTYPE') !== false) {
            return null; // un mapa no trae DOCTYPE: con uno se podrían pedir archivos del servidor
        }
        $xml = self::xml($body);

        return $xml !== null ? new self(self::locs($xml, 'sitemap'), self::locs($xml, 'url')) : self::byHand($body, stripos($m[0][0], 'sitemapindex') !== false);
    }

    private static function xml(string $body): ?SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } catch (Throwable) {
            $xml = false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $xml instanceof SimpleXMLElement ? $xml : null;
    }

    /** @return list<string> */
    private static function locs(SimpleXMLElement $xml, string $parent): array
    {
        $out = [];
        // Solo el `loc` propio: el de `<image:image>` es una foto.
        foreach ($xml->xpath("//*[local-name()='{$parent}']/*[local-name()='loc']") ?: [] as $loc) {
            $value = trim((string) $loc);
            if ($value !== '') {
                $out[] = $value;
            }
        }

        return $out;
    }

    /** Un XML con un error sigue siendo una lista de direcciones. */
    private static function byHand(string $body, bool $index): ?self
    {
        preg_match_all('~<loc>\s*(?:<!\[CDATA\[\s*)?([^<\]\s]+)~i', $body, $found);
        $locs = array_map(fn (string $url): string => html_entity_decode($url, ENT_QUOTES | ENT_XML1), $found[1]);
        if ($locs === []) {
            return null;
        }

        return $index ? new self($locs, []) : new self([], $locs);
    }
}
