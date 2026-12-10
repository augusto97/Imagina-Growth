<?php

declare(strict_types=1);

namespace App\Domain\Platform\Branding;

use DOMDocument;
use DOMElement;

/**
 * Revisa un SVG antes de guardarlo como logo, ícono o favicon: se rechaza (con el motivo en palabras) todo lo que pueda
 * correr código o traer algo de afuera. No se «limpia» a medias: un SVG con algo de eso se devuelve para que lo exporten
 * sin scripts (cualquier editor lo hace). Además se sirve con una CSP que no deja correr nada y `nosniff`.
 *
 * Nunca se cargan entidades externas: se rechaza cualquier DOCTYPE antes de leerlo y se lee con `LIBXML_NONET`, sin
 * `LIBXML_NOENT`.
 */
final class SvgSanitizer
{
    /** Elementos que corren código o incrustan otro documento. */
    private const FORBIDDEN = ['script', 'foreignobject', 'iframe', 'embed', 'object', 'handler', 'listener', 'audio', 'video', 'canvas'];

    /** Animaciones que podrían cambiar un enlace a `javascript:`. */
    private const ANIMATIONS = ['set', 'animate', 'animatemotion', 'animatetransform', 'animatecolor'];

    /**
     * Los problemas del SVG (lista vacía si se puede usar): claves de `reasons()`.
     *
     * @return list<string>
     */
    public static function problems(string $svg): array
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $svg) === 1) {
            return ['doctype'];
        }
        if (preg_match('/<\?xml-stylesheet/i', $svg) === 1) {
            return ['external'];
        }
        $doc = self::load($svg);
        if ($doc === null) {
            return ['invalid'];
        }
        $root = $doc->documentElement;
        if (! $root instanceof DOMElement || strtolower($root->localName ?? '') !== 'svg') {
            return ['not_svg'];
        }

        $problems = [];
        foreach ($doc->getElementsByTagName('*') as $el) {
            $name = strtolower($el->localName ?? '');
            if (in_array($name, self::FORBIDDEN, true)) {
                $problems['script'] = true;
            }
            if (in_array($name, self::ANIMATIONS, true) && preg_match('/href/i', $el->getAttribute('attributeName')) === 1) {
                $problems['script'] = true;
            }
            if ($name === 'style' && self::unsafeCss((string) $el->textContent)) {
                $problems['external'] = true;
            }
            foreach ($el->attributes ?? [] as $attr) {
                $attrName = strtolower($attr->localName ?? $attr->nodeName);
                $value = (string) $attr->nodeValue;
                if (str_starts_with($attrName, 'on')) {
                    $problems['events'] = true;
                }
                if (self::hasJavascript($value)) {
                    $problems['script'] = true;
                }
                if (in_array($attrName, ['href', 'src'], true) && ! self::safeReference($value)) {
                    $problems['external'] = true;
                }
                if ($attrName === 'style' && self::unsafeCss($value)) {
                    $problems['external'] = true;
                }
            }
        }

        return array_keys($problems);
    }

    /**
     * Ancho y alto del dibujo (del viewBox o de width/height), o null si no se pueden leer.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function size(string $svg): ?array
    {
        $doc = self::load($svg);
        $root = $doc?->documentElement;
        if (! $root instanceof DOMElement) {
            return null;
        }
        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
        if (is_array($box) && count($box) === 4 && (float) $box[2] > 0 && (float) $box[3] > 0) {
            return [(float) $box[2], (float) $box[3]];
        }
        $w = (float) $root->getAttribute('width');
        $h = (float) $root->getAttribute('height');

        return $w > 0 && $h > 0 ? [$w, $h] : null;
    }

    /** @return array<string, string> el motivo de cada problema, para la persona */
    public static function reasons(): array
    {
        return [
            'doctype' => __('El SVG trae una declaración DOCTYPE o entidades. Expórtalo de nuevo como SVG simple.'),
            'invalid' => __('El archivo no es un SVG válido.'),
            'not_svg' => __('El archivo no es un SVG.'),
            'script' => __('El SVG trae scripts o contenido incrustado. Expórtalo de nuevo sin scripts (por ejemplo, «SVG optimizado»).'),
            'events' => __('El SVG trae código que se ejecuta al tocarlo (atributos on…). Expórtalo de nuevo sin scripts.'),
            'external' => __('El SVG carga cosas de otros sitios (enlaces, imágenes o estilos externos). Incrusta todo en el archivo.'),
        ];
    }

    private static function load(string $svg): ?DOMDocument
    {
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $ok = $doc->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $ok === true ? $doc : null;
    }

    /** Solo anclas internas (#id) o imágenes incrustadas en base64. */
    private static function safeReference(string $value): bool
    {
        $v = trim($value);

        return $v === '' || str_starts_with($v, '#') || preg_match('#^data:image/(png|jpe?g|webp|gif);base64,[A-Za-z0-9+/=\s]+$#i', $v) === 1;
    }

    private static function hasJavascript(string $value): bool
    {
        $compact = strtolower((string) preg_replace('/[\s\x00-\x1F]+/', '', html_entity_decode($value, ENT_QUOTES | ENT_HTML5)));

        return str_contains($compact, 'javascript:') || str_contains($compact, 'vbscript:');
    }

    /** CSS que importa, trae algo de afuera o corre código. `url(#id)` (degradados, máscaras) sí se puede. */
    private static function unsafeCss(string $css): bool
    {
        $compact = strtolower((string) preg_replace('/\s+/', '', $css));
        if (str_contains($compact, '@import') || str_contains($compact, 'expression(') || self::hasJavascript($css)) {
            return true;
        }
        preg_match_all('/url\(([^)]*)\)/', $compact, $m);
        foreach ($m[1] as $ref) {
            if (! self::safeReference(trim($ref, '\'"'))) {
                return true;
            }
        }

        return false;
    }
}
