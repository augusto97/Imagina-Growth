<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Reader;

use App\Domain\Commerce\Feed\FeedProblem;
use InflateContext;
use ZipArchive;

/**
 * Deja el archivo de productos listo para leer (0.95.0): descomprimido (`.gz` o `.zip`), en UTF-8 y sin las letras invisibles que el XML no
 * permite. Todo pasa de a pedazos: ni un archivo de 100 MB ni un comprimido que crece sin fin se tienen enteros en memoria, y el tope se revisa
 * mientras sale, no al final.
 *
 * La codificación se reconoce por lo que trae, no por lo que dice: hay programas que escriben «ISO-8859-1» y mandan UTF-8, y al revés. Una letra
 * cortada a la mitad (una descripción recortada por bytes) no convierte todo el archivo: se quita esa.
 */
final class PlainFile
{
    /** Hasta cuánto se lee, ya descomprimido. */
    public const MAX_BYTES = 100 * 1024 * 1024;

    private const CHUNK = 65_536;

    /** Lo que se le da de una vez al que descomprime: un pedazo mayor puede volverse decenas de megas. */
    private const PACKED_CHUNK = 8192;

    /** Las que Windows-1252 cubre: se leen con él. */
    private const LEGACY = ['iso-8859-1', 'iso-8859-15', 'iso8859-1', 'latin1', 'latin-1', 'windows-1252', 'cp1252', 'us-ascii', 'ascii'];

    private const NAMES = ['xml', 'txt', 'tsv', 'csv', 'rss', 'atom'];

    /** @throws FeedProblem */
    public static function write(string $from, string $to, int $max = self::MAX_BYTES): void
    {
        $out = fopen($to, 'wb');
        if ($out === false) {
            throw new FeedProblem('unreadable');
        }
        $self = new self($out, $max);
        try {
            foreach (self::unpacked($from) as $piece) {
                $self->add($piece);
            }
            $self->end();
        } finally {
            fclose($out);
        }
        $self->fix($to);
    }

    private int $written = 0;

    /** Lo que quedó a la mitad de una letra al final del pedazo anterior. */
    private string $rest = '';

    /** `UTF-16LE` o `UTF-16BE` si el archivo empieza con su marca. */
    private ?string $wide = null;

    private bool $started = false;

    /** Letras de más de un byte bien escritas y bytes que no son una letra en UTF-8. */
    private int $good = 0;

    private int $bad = 0;

    /** @param  resource  $out */
    private function __construct(private $out, private readonly int $max) {}

    private function add(string $piece): void
    {
        if (! $this->started) {
            $piece = $this->rest.$piece;
            $this->rest = '';
            if (strlen($piece) < 3) {
                $this->rest = $piece;

                return;
            }
            $this->started = true;
            $this->wide = str_starts_with($piece, "\xFF\xFE") ? 'UTF-16LE' : (str_starts_with($piece, "\xFE\xFF") ? 'UTF-16BE' : null);
            $piece = $this->wide !== null ? substr($piece, 2) : (str_starts_with($piece, "\xEF\xBB\xBF") ? substr($piece, 3) : $piece);
        }
        $piece = $this->rest.$piece;
        if ($this->wide !== null) {
            $whole = strlen($piece) - strlen($piece) % 2;
            $high = $whole >= 2 ? ord($piece[$this->wide === 'UTF-16LE' ? $whole - 1 : $whole - 2]) : 0;
            $whole -= $high >= 0xD8 && $high <= 0xDB ? 2 : 0; // un emoji son dos mitades: se espera la otra
            $this->rest = substr($piece, $whole);
            $piece = (string) mb_convert_encoding(substr($piece, 0, $whole), 'UTF-8', $this->wide);
        } else {
            $cut = self::cutLetter($piece);
            $this->rest = substr($piece, strlen($piece) - $cut);
            $piece = substr($piece, 0, strlen($piece) - $cut);
        }
        $this->count($piece);
        $this->put($piece);
    }

    private function end(): void
    {
        if ($this->rest !== '') {
            $this->started = true;
            $this->count($this->rest);
            $this->put($this->rest);
            $this->rest = '';
        }
    }

    private function put(string $piece): void
    {
        $this->written += strlen($piece);
        if ($this->written > $this->max) {
            throw new FeedProblem('too_big');
        }
        fwrite($this->out, (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', ' ', $piece));
    }

    /** Cuántos bytes del final son una letra que sigue en el pedazo siguiente. */
    private static function cutLetter(string $piece): int
    {
        for ($back = 1; $back <= min(3, strlen($piece)); $back++) {
            $byte = ord($piece[strlen($piece) - $back]);
            if ($byte < 0x80) {
                return 0;
            }
            if ($byte >= 0xC0) {
                $size = $byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : 2);

                return $size > $back ? $back : 0;
            }
        }

        return 0;
    }

    private function count(string $piece): void
    {
        $high = preg_match_all('/[\x80-\xFF]/', $piece);
        if ($high === 0 || $high === false) {
            return;
        }
        if (mb_check_encoding($piece, 'UTF-8')) {
            $this->good += (int) preg_match_all('/[\xC2-\xF4]/', $piece);

            return;
        }
        preg_match_all('/[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}/', $piece, $m);
        $this->good += count($m[0]);
        $this->bad += $high - strlen(implode('', $m[0]));
    }

    /** Si no quedó en UTF-8 (o dice que es otra cosa), una segunda pasada lo arregla. La mayoría no la necesita. */
    private function fix(string $path): void
    {
        $head = (string) file_get_contents($path, false, null, 0, 512);
        $says = preg_match('/^\s*<\?xml[^>]*\bencoding\s*=\s*["\']([\w.:-]+)["\']/i', $head, $m) === 1 ? strtolower($m[1]) : null;
        $legacy = in_array($says, self::LEGACY, true);
        if ($says !== null && ! $legacy && ! in_array($says, ['utf-8', 'utf8', 'utf-16', 'utf-16le', 'utf-16be'], true)) {
            return; // una que solo conoce el lector de XML
        }
        $convert = $this->bad > 0 && $this->bad >= $this->good;
        $relabel = $says !== null && ! in_array($says, ['utf-8', 'utf8'], true);
        if ($this->bad === 0 && ! $relabel) {
            return;
        }
        $in = fopen($path, 'rb');
        $out = fopen($path.'.utf8', 'wb');
        if ($in === false || $out === false) {
            throw new FeedProblem('unreadable');
        }
        $this->out = $out;
        $this->written = 0;
        $first = true;
        $rest = '';
        while (! feof($in)) {
            $piece = $rest.fread($in, self::CHUNK);
            $rest = '';
            if (! $convert && ! feof($in) && ($cut = self::cutLetter($piece)) > 0) {
                $rest = substr($piece, -$cut);
                $piece = substr($piece, 0, -$cut);
            }
            $piece = $convert ? mb_convert_encoding($piece, 'UTF-8', 'Windows-1252') : ($this->bad > 0 ? self::scrub($piece) : $piece);
            if ($first) {
                $piece = (string) preg_replace('/^(\s*<\?xml[^>]*\bencoding\s*=\s*["\'])[\w.:-]+/i', '${1}UTF-8', $piece);
                $first = false;
            }
            $this->put($piece);
        }
        fclose($in);
        fclose($out);
        rename($path.'.utf8', $path);
    }

    /** Sin los bytes que no son una letra. */
    private static function scrub(string $piece): string
    {
        $before = mb_substitute_character();
        mb_substitute_character('none');
        $clean = mb_scrub($piece, 'UTF-8');
        mb_substitute_character($before);

        return $clean;
    }

    /** @return iterable<string> */
    private static function unpacked(string $path): iterable
    {
        $head = (string) file_get_contents($path, false, null, 0, 8);

        return match (true) {
            str_starts_with($head, "\x1f\x8b") => self::gz($path),
            str_starts_with($head, "PK\x03\x04") => self::zip($path),
            str_starts_with($head, "\xD0\xCF\x11\xE0") => throw new FeedProblem('excel'),
            str_starts_with($head, '%PDF'), str_starts_with($head, "\x89PNG"), str_starts_with($head, "\xFF\xD8\xFF"), str_starts_with($head, 'BZh'), str_starts_with($head, "Rar!\x1a") => throw new FeedProblem('unknown_format'),
            default => self::read(fopen($path, 'rb')),
        };
    }

    /**
     * @param  resource|false  $in
     * @return iterable<string>
     */
    private static function read($in): iterable
    {
        if ($in === false) {
            throw new FeedProblem('unreadable');
        }
        try {
            while (! feof($in)) {
                $piece = fread($in, self::CHUNK);
                if ($piece === false) {
                    throw new FeedProblem('broken');
                }
                yield $piece;
            }
        } finally {
            fclose($in);
        }
    }

    /**
     * Uno o varios gzip seguidos. Uno que no llegó hasta el final está cortado, aunque lo que alcanzó a llegar se lea bien.
     *
     * @return iterable<string>
     */
    private static function gz(string $path): iterable
    {
        $in = fopen($path, 'rb');
        if ($in === false) {
            throw new FeedProblem('unreadable');
        }
        try {
            $context = self::inflate();
            $fed = 0;
            while (! feof($in)) {
                $piece = (string) fread($in, self::PACKED_CHUNK);
                while ($piece !== '') {
                    $fed += strlen($piece);
                    $out = @inflate_add($context, $piece);
                    if ($out === false) {
                        throw new FeedProblem('broken');
                    }
                    yield $out;
                    $left = inflate_get_status($context) === ZLIB_STREAM_END ? $fed - inflate_get_read_len($context) : 0;
                    $piece = $left > 0 ? substr($piece, -$left) : '';
                    if ($piece !== '') {
                        if (! str_starts_with($piece, "\x1f")) {
                            return; // relleno después del final
                        }
                        [$context, $fed] = [self::inflate(), 0];
                    }
                }
            }
            if (inflate_get_status($context) !== ZLIB_STREAM_END) {
                throw new FeedProblem('broken');
            }
        } finally {
            fclose($in);
        }
    }

    private static function inflate(): InflateContext
    {
        return inflate_init(ZLIB_ENCODING_GZIP) ?: throw new FeedProblem('unreadable');
    }

    /** @return iterable<string> el archivo de productos que viene adentro: el primero con un nombre conocido o, si ninguno lo tiene, el primero */
    private static function zip(string $path): iterable
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new FeedProblem('broken');
        }
        try {
            if ($zip->locateName('xl/workbook.xml') !== false) {
                throw new FeedProblem('excel');
            }
            $files = [];
            for ($i = 0; $i < min($zip->numFiles, 200); $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (! str_ends_with($name, '/') && ! str_starts_with($name, '__MACOSX/') && ! str_starts_with(basename($name), '.')) {
                    $files[$i] = in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::NAMES, true) ? 0 : 1;
                }
            }
            asort($files); // conserva el orden entre los que empatan
            $stream = $files === [] ? false : $zip->getStreamIndex((int) array_key_first($files));
            if ($stream === false) {
                throw new FeedProblem($files === [] ? 'empty' : 'broken');
            }
            yield from self::read($stream);
        } finally {
            $zip->close();
        }
    }
}
