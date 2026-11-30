<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Extractors;

use App\Domain\Knowledge\Data\ExtractedText;

/**
 * Texto libre, TXT y Markdown: los `#` son títulos de sección, una línea en blanco separa párrafos y las listas quedan
 * una por línea. Del Markdown se quitan los adornos (`**`, `_`, `` ` ``) y un enlace queda como «texto (url)».
 * Un TXT que no es UTF-8 se lee como Windows-1252 (lo que guarda el Bloc de notas viejo).
 */
final class TextExtractor
{
    public function extract(string $raw, ?string $title = null): ExtractedText
    {
        $text = self::utf8($raw);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $blocks = [];
        $paragraph = [];
        $flush = function () use (&$paragraph, &$blocks): void {
            $joined = trim(implode("\n", $paragraph));
            if ($joined !== '') {
                $blocks[] = ['heading' => false, 'text' => $joined];
            }
            $paragraph = [];
        };
        foreach (explode("\n", $text) as $line) {
            $line = rtrim($line);
            if (trim($line) === '' || preg_match('/^\s*([-*_=]\s*){3,}$/', $line) === 1) {
                $flush();

                continue;
            }
            if (preg_match('/^\s{0,3}#{1,6}\s+(.+?)\s*#*\s*$/u', $line, $m) === 1) {
                $flush();
                $blocks[] = ['heading' => true, 'text' => self::inline($m[1])];

                continue;
            }
            $line = (string) preg_replace('/^\s*(?:[-*+•]|\d+[.)])\s+/u', '• ', $line);
            $paragraph[] = self::inline(trim($line));
        }
        $flush();

        return new ExtractedText($title, $blocks);
    }

    public static function utf8(string $raw): string
    {
        $raw = (string) preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        if (! mb_check_encoding($raw, 'UTF-8')) {
            $raw = (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }

        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $raw);
    }

    private static function inline(string $line): string
    {
        $line = (string) preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $line);
        $line = (string) preg_replace('/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/u', '$1 ($2)', $line);
        $line = (string) preg_replace('/(\*\*|__|`)/u', '', $line);

        return trim((string) preg_replace('/(?<![\p{L}\p{N}])[*_](\S(?:.*?\S)?)[*_](?![\p{L}\p{N}])/u', '$1', $line));
    }
}
