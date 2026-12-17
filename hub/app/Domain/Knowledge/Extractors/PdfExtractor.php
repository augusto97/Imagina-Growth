<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Extractors;

use App\Domain\Knowledge\Data\ExtractedText;
use App\Domain\Knowledge\Support\KnowledgeFailure;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * PDF con `smalot/pdfparser` (PHP puro, sin binarios en el servidor). Se lee el texto página por página y se arman
 * párrafos: una línea que no termina en punto se une con la siguiente; una línea corta en MAYÚSCULAS es un título de
 * sección. Un PDF escaneado (solo imágenes) no trae texto: falla con `pdf_no_text`. Uno con contraseña, `pdf_protected`.
 *
 * Topes (0.67.0, seguridad E7): más de `igr-ai.knowledge.pdf_max_pages` páginas (contadas en el archivo antes de leerlo
 * y otra vez en el documento leído) o más de `pdf_max_seconds` segundos sacando el texto, y falla con `too_large`
 * («demasiado grande, pártela»): un PDF de miles de páginas u objetos no deja ocupado el worker de la IA.
 */
final class PdfExtractor
{
    /** Una página del árbol de páginas (`/Type /Page`, no `/Pages`). */
    private const PAGE_OBJECT = '#/Type\s*/Page(?![A-Za-z])#';

    public function extract(string $path, ?string $title = null): ExtractedText
    {
        $maxPages = max(1, (int) config('igr-ai.knowledge.pdf_max_pages', 300));
        $deadline = microtime(true) + max(1, (int) config('igr-ai.knowledge.pdf_max_seconds', 60));
        if (self::declaredPages($path) > $maxPages) {
            throw new KnowledgeFailure('too_large');
        }
        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(64 * 1024 * 1024);
        try {
            $document = (new Parser([], $config))->parseFile($path);
            $pages = $document->getPages();
            $docTitle = trim((string) ($document->getDetails()['Title'] ?? ''));
        } catch (Throwable $e) {
            throw new KnowledgeFailure(str_contains(strtolower($e->getMessage()), 'secured') || str_contains(strtolower($e->getMessage()), 'encrypt')
                ? 'pdf_protected' : 'unreadable');
        }
        // Las páginas que van dentro de flujos de objetos comprimidos no se ven en el archivo: se cuentan otra vez aquí.
        if (count($pages) > $maxPages) {
            throw new KnowledgeFailure('too_large');
        }

        $blocks = [];
        foreach ($pages as $page) {
            if (microtime(true) > $deadline) {
                throw new KnowledgeFailure('too_large');
            }
            try {
                $text = (string) $page->getText();
            } catch (Throwable) {
                continue;
            }
            foreach (self::blocks($text) as $block) {
                $blocks[] = $block;
            }
        }
        $result = new ExtractedText($title ?? ($docTitle !== '' ? mb_substr($docTitle, 0, 200) : null), $blocks);
        if ($result->isEmpty()) {
            throw new KnowledgeFailure('pdf_no_text');
        }

        return $result;
    }

    /**
     * Cuántas páginas declara el archivo sin leerlo con el parser (por trozos, sin cargarlo entero en memoria).
     */
    public static function declaredPages(string $path): int
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return 0;
        }
        $count = 0;
        $tail = '';
        while (! feof($handle)) {
            $chunk = fread($handle, 1024 * 1024);
            if ($chunk === false || $chunk === '') {
                break;
            }
            // Lo último del trozo anterior se vuelve a mirar con este (una marca partida entre los dos), sin contar dos
            // veces lo que ya se contó entero ahí.
            $window = $tail.$chunk;
            $count += preg_match_all(self::PAGE_OBJECT, $window) - ($tail === '' ? 0 : preg_match_all(self::PAGE_OBJECT, $tail));
            $tail = substr($window, -64);
        }
        fclose($handle);

        return $count;
    }

    /** @return list<array{heading: bool, text: string}> */
    public static function blocks(string $text): array
    {
        $text = TextExtractor::utf8($text);
        $lines = preg_split('/\R/u', $text) ?: [];
        $blocks = [];
        $paragraph = '';
        $flush = function () use (&$paragraph, &$blocks): void {
            $p = trim((string) preg_replace('/\s+/u', ' ', $paragraph));
            if ($p !== '') {
                $blocks[] = ['heading' => false, 'text' => $p];
            }
            $paragraph = '';
        };
        foreach ($lines as $line) {
            $line = trim((string) preg_replace('/[ \t]+/u', ' ', $line));
            if ($line === '' || preg_match('/^(p[aá]gina\s+)?\d+(\s*(de|\/)\s*\d+)?$/iu', $line) === 1) {
                $flush();

                continue;
            }
            if (self::looksLikeHeading($line)) {
                $flush();
                $blocks[] = ['heading' => true, 'text' => mb_convert_case(mb_strtolower($line), MB_CASE_TITLE)];

                continue;
            }
            // Un guion de corte al final de la línea une la palabra.
            $paragraph = str_ends_with($paragraph, '-') ? mb_substr($paragraph, 0, -1).$line : ($paragraph === '' ? $line : $paragraph.' '.$line);
            if (preg_match('/[.!?:]["»”)]?$/u', $line) === 1) {
                $flush();
            }
        }
        $flush();

        return $blocks;
    }

    private static function looksLikeHeading(string $line): bool
    {
        $letters = (string) preg_replace('/[^\p{L}]/u', '', $line);

        return mb_strlen($letters) >= 4 && mb_strlen($line) <= 80 && $letters === mb_strtoupper($letters) && preg_match('/[.,;]$/u', $line) !== 1;
    }
}
