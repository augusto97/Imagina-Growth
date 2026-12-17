<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Extractors;

use App\Domain\Knowledge\Data\ExtractedText;
use App\Domain\Knowledge\Support\KnowledgeFailure;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * Word (.docx) sin librerías: un DOCX es un zip con `word/document.xml`. Se leen los párrafos en orden (los de estilo
 * «Título 1…», «Heading 1…» o «Title» son títulos de sección) y las tablas fila por fila («celda | celda»).
 * El XML se carga sin red ni entidades externas y con tope de tamaño (un zip pequeño no puede inflarse sin fin).
 *
 * 0.67.0 (seguridad, E5): un `document.xml` de Word nunca trae DOCTYPE ni entidades declaradas; si los trae, no se lee
 * (`unreadable`). Así unas entidades anidadas («billion laughs») no se expanden a gigas al leer el texto, y sin
 * `LIBXML_PARSEHUGE` libxml conserva sus topes de profundidad, de largo de texto y de amplificación de entidades.
 */
final class DocxExtractor
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const MAX_XML_BYTES = 40 * 1024 * 1024;

    public function extract(string $path, ?string $title = null): ExtractedText
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new KnowledgeFailure('unreadable');
        }
        try {
            $stat = $zip->statName('word/document.xml');
            if ($stat === false) {
                throw new KnowledgeFailure('unreadable');
            }
            if ((int) $stat['size'] > self::MAX_XML_BYTES) {
                throw new KnowledgeFailure('too_large');
            }
            $xml = $zip->getFromName('word/document.xml');
        } finally {
            $zip->close();
        }
        if (! is_string($xml) || $xml === '' || self::declaresEntities($xml)) {
            throw new KnowledgeFailure('unreadable');
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $loaded) {
            throw new KnowledgeFailure('unreadable');
        }
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', self::W);
        $body = Xml::first($xp, '/w:document/w:body');
        if (! $body instanceof DOMElement) {
            throw new KnowledgeFailure('unreadable');
        }

        $blocks = [];
        foreach ($body->childNodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            if ($node->localName === 'p') {
                $text = self::paragraphText($xp, $node);
                if ($text !== '') {
                    $blocks[] = ['heading' => self::isHeading($xp, $node), 'text' => $text];
                }
            } elseif ($node->localName === 'tbl') {
                foreach (Xml::elements($xp, './w:tr', $node) as $row) {
                    $cells = [];
                    foreach (Xml::elements($xp, './w:tc', $row) as $cell) {
                        $parts = [];
                        foreach (Xml::elements($xp, './w:p', $cell) as $p) {
                            if (($t = self::paragraphText($xp, $p)) !== '') {
                                $parts[] = $t;
                            }
                        }
                        $cells[] = implode(' ', $parts);
                    }
                    $line = trim(implode(' | ', $cells), ' |');
                    if ($line !== '') {
                        $blocks[] = ['heading' => false, 'text' => $line];
                    }
                }
            }
        }

        return new ExtractedText($title, $blocks);
    }

    /**
     * ¿Trae un DOCTYPE o declara entidades? (también en UTF-16, que libxml acepta: se buscan sin los bytes nulos).
     */
    public static function declaresEntities(string $xml): bool
    {
        $head = str_replace("\0", '', $xml);

        return stripos($head, '<!DOCTYPE') !== false || stripos($head, '<!ENTITY') !== false;
    }

    private static function paragraphText(DOMXPath $xp, DOMElement $p): string
    {
        $out = '';
        foreach (Xml::elements($xp, './/w:t|.//w:tab|.//w:br|.//w:cr', $p) as $node) {
            $out .= match ($node->localName) {
                't' => $node->textContent,
                'tab' => ' ',
                default => "\n",
            };
        }

        return trim((string) preg_replace('/[ \t]+/u', ' ', $out));
    }

    private static function isHeading(DOMXPath $xp, DOMElement $p): bool
    {
        $style = Xml::text($xp, './w:pPr/w:pStyle/@w:val', $p);
        if (preg_match('/^(heading|t[ií]tulo|titulo|title|encabezado)\s*\d*$/iu', $style) === 1) {
            return true;
        }

        return Xml::first($xp, './w:pPr/w:outlineLvl', $p) !== null;
    }
}
