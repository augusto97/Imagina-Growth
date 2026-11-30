<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Extractors;

use App\Domain\Knowledge\Data\ExtractedText;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * Una página web a texto: se queda con el contenido y quita lo que se repite en todas las páginas (menú, encabezado,
 * pie, barras laterales, avisos de cookies, formularios, scripts). Si hay `<main>`, `<article>` o `role="main"`, solo
 * eso. Los `h1`–`h4` son títulos de sección; párrafos, listas, celdas y definiciones son párrafos. Sirve igual para
 * WordPress con Elementor (se quitan sus bloques de encabezado y pie, no sus widgets de contenido).
 */
final class HtmlExtractor
{
    private const DROP_TAGS = ['script', 'style', 'noscript', 'template', 'svg', 'canvas', 'iframe', 'form', 'button', 'select', 'input', 'textarea',
        'nav', 'header', 'footer', 'aside', 'dialog', 'video', 'audio', 'object', 'embed', 'picture', 'img', 'map'];

    private const DROP_ROLES = ['navigation', 'banner', 'contentinfo', 'complementary', 'dialog', 'alertdialog', 'search'];

    /** Clases o IDs de lo que no es contenido (por partes: «site-header», «elementor-location-footer», «menu-item»). */
    private const DROP_NAMES = '/(^|[-_])(menu|menus|nav|navbar|navigation|header|footer|cookie|cookies|gdpr|consent|breadcrumb|breadcrumbs|sidebar|popup|modal|share|sharing|social|skip-link|screen-reader-text|newsletter|related)([-_]|$)/';

    private const BLOCK_TAGS = ['p', 'li', 'dt', 'dd', 'blockquote', 'pre', 'figcaption', 'caption', 'address', 'summary'];

    private const KEEP = ['html', 'body', 'main', 'article'];

    public function extract(string $html, ?string $title = null): ExtractedText
    {
        $result = $this->read($html, $title, true);

        // Un tema que envuelve todo en una clase «de encabezado» no deja la página vacía: se lee sin mirar las clases.
        return $result->isEmpty() ? $this->read($html, $title, false) : $result;
    }

    private function read(string $html, ?string $title, bool $byNames): ExtractedText
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.TextExtractor::utf8($html), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xp = new DOMXPath($dom);

        $pageTitle = $title ?? self::title($xp);
        $root = Xml::first($xp, '//main') ?? Xml::first($xp, '//*[@role="main"]') ?? Xml::first($xp, '//article') ?? Xml::first($xp, '//body');
        if (! $root instanceof DOMElement) {
            return new ExtractedText($pageTitle, []);
        }
        $this->clean($root, $byNames);
        $blocks = [];
        $seen = [];
        $this->walk($root, $blocks, $seen);

        return new ExtractedText($pageTitle, $blocks);
    }

    private static function title(DOMXPath $xp): ?string
    {
        $title = Xml::text($xp, '//meta[@property="og:title"]/@content');
        foreach (['//title', '//h1'] as $query) {
            $title = $title !== '' ? $title : Xml::text($xp, $query);
        }

        return $title !== '' ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $title)), 0, 200) : null;
    }

    private function clean(DOMElement $root, bool $byNames): void
    {
        $remove = [];
        foreach ($root->getElementsByTagName('*') as $el) {
            /** @var DOMElement $el */
            $tag = strtolower($el->tagName);
            if (in_array($tag, self::KEEP, true)) {
                continue;
            }
            $names = strtolower($el->getAttribute('class').' '.$el->getAttribute('id'));
            $byName = false;
            foreach ($byNames ? (preg_split('/\s+/', trim($names)) ?: []) : [] as $token) {
                // «has-sidebar», «no-header», «is-menu-open» describen el contenedor, no son el menú.
                if ($token !== '' && preg_match('/^(has|no|with|without|is|show|hide)-/', $token) !== 1 && preg_match(self::DROP_NAMES, $token) === 1) {
                    $byName = true;
                    break;
                }
            }
            if (in_array($tag, self::DROP_TAGS, true) || in_array(strtolower($el->getAttribute('role')), self::DROP_ROLES, true)
                || $el->hasAttribute('hidden') || strtolower($el->getAttribute('aria-hidden')) === 'true' || $byName) {
                $remove[] = $el;
            }
        }
        foreach ($remove as $el) {
            $el->parentNode?->removeChild($el);
        }
    }

    /**
     * @param  list<array{heading: bool, text: string}>  $blocks
     * @param  array<string, true>  $seen
     */
    private function walk(DOMNode $node, array &$blocks, array &$seen): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $this->add($blocks, $seen, $child->textContent, false);

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (preg_match('/^h[1-4]$/', $tag) === 1) {
                $this->add($blocks, $seen, $child->textContent, true);
            } elseif (in_array($tag, ['h5', 'h6'], true) || in_array($tag, self::BLOCK_TAGS, true)) {
                $this->add($blocks, $seen, self::inlineText($child), false);
            } elseif ($tag === 'tr') {
                $cells = [];
                foreach ($child->childNodes as $cell) {
                    if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                        $cells[] = trim((string) preg_replace('/\s+/u', ' ', $cell->textContent));
                    }
                }
                $this->add($blocks, $seen, trim(implode(' | ', $cells), ' |'), false);
            } elseif ($tag === 'br') {
                continue;
            } else {
                $this->walk($child, $blocks, $seen);
            }
        }
    }

    /** Texto de un bloque con sus enlaces útiles («Agenda aquí (https://…)»). */
    private static function inlineText(DOMElement $el): string
    {
        $out = '';
        foreach ($el->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'a') {
                $text = trim($child->textContent);
                $href = trim($child->getAttribute('href'));
                $out .= $text.(preg_match('#^(https?://|mailto:|tel:)#i', $href) === 1 && ! str_contains($text, $href) ? ' ('.$href.')' : '');
            } elseif ($child instanceof DOMElement && strtolower($child->tagName) === 'br') {
                $out .= ' ';
            } else {
                $out .= $child->textContent;
            }
        }

        return $out;
    }

    /**
     * @param  list<array{heading: bool, text: string}>  $blocks
     * @param  array<string, true>  $seen
     */
    private function add(array &$blocks, array &$seen, string $text, bool $heading): void
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($text === '' || mb_strlen((string) preg_replace('/[^\p{L}\p{N}]/u', '', $text)) < 2) {
            return;
        }
        // Lo repetido (un mismo aviso en varias columnas, el título repetido por el tema) entra una vez.
        $key = ($heading ? 'h:' : 'p:').mb_strtolower($text);
        if (isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;
        $blocks[] = ['heading' => $heading, 'text' => mb_substr($text, 0, 4000)];
    }
}
