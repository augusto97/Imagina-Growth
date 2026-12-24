<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

use ValueError;

/**
 * Las letras de un correo (0.96.0, docs/diseno/correo-que-entra.md §8): cada parte puede venir en otra codificación, un asunto con tildes
 * viene como «=?utf-8?Q?=C2=BFHola=3F?=» (RFC 2047) y el nombre de un archivo, partido en pedazos (RFC 2231). Aquí todo sale en UTF-8 y sin
 * lanzar errores: un correo mal hecho se lee lo mejor que se pueda.
 */
final class MimeWords
{
    /** Los nombres que PHP no conoce o que en la práctica quieren decir otra cosa: casi todo lo que dice «iso-8859-1» es windows-1252. */
    private const ALIASES = [
        'iso-8859-1' => 'windows-1252', 'iso8859-1' => 'windows-1252', 'iso_8859-1' => 'windows-1252', 'latin1' => 'windows-1252', 'latin-1' => 'windows-1252',
        'cp1252' => 'windows-1252', 'cp-1252' => 'windows-1252', 'x-ansi' => 'windows-1252', 'macintosh' => 'mac', 'x-mac-roman' => 'mac',
        'iso-8859-8-i' => 'iso-8859-8', 'gb2312' => 'gb18030', 'gbk' => 'gb18030', 'ks_c_5601-1987' => 'uhc', 'x-sjis' => 'sjis',
    ];

    /** Lo que se lee como UTF-8 si lo es. */
    private const PLAIN = ['', 'utf-8', 'utf8', 'us-ascii', 'ascii', 'ansi_x3.4-1968', 'unknown-8bit', 'x-unknown', 'binary', 'default'];

    /** Una cabecera, en una línea y con sus palabras codificadas en letras de siempre. */
    public static function decode(string $value): string
    {
        $value = self::unfold($value);
        if (str_contains($value, '=?')) {
            // El espacio entre dos palabras codificadas solo las separa: juntas son una frase, y una letra puede venir partida entre las dos.
            $value = (string) preg_replace('/\?=[ \t]+(?==\?[^?\s]+\?[bq]\?)/i', '?=', $value);
            $value = (string) preg_replace_callback('/(?:=\?[^?\s]+\?[bq]\?[^?]*\?=)+/i', fn (array $m): string => self::words($m[0]), $value);
        }

        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', self::utf8($value, null)));
    }

    /** Los renglones que siguen (empiezan con un espacio) son de la misma cabecera. */
    public static function unfold(string $value): string
    {
        return trim((string) preg_replace('/\r?\n[ \t]*/', ' ', $value));
    }

    /**
     * Lo principal de una cabecera y sus datos: `text/plain; charset="utf-8"` → `['text/plain', ['charset' => 'utf-8']]`.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public static function params(string $value): array
    {
        $value = self::unfold($value);
        $main = strtolower(trim(explode(';', $value, 2)[0]));
        preg_match_all('/;\s*([^\s=;"]+)\s*=\s*("(?:[^"\\\\]++|\\\\.)*+"|[^;]*)/s', $value, $m, PREG_SET_ORDER);
        $out = [];
        $pieces = [];
        foreach ($m as [, $name, $text]) {
            $name = strtolower($name);
            $text = trim($text);
            $text = strlen($text) > 1 && $text[0] === '"' ? (string) preg_replace('/\\\\(.)/s', '$1', substr($text, 1, -1)) : $text;
            if (preg_match('/^([^*]+)\*(?:(\d{1,3})(\*?))?$/', $name, $p) === 1) {
                $pieces[$p[1]][(int) ($p[2] ?? 0)] = [$text, ! isset($p[2]) || ($p[3] ?? '') === '*'];
            } else {
                $out[$name] ??= self::decode($text);
            }
        }
        foreach ($pieces as $name => $list) {
            ksort($list);
            $charset = null;
            $bytes = '';
            foreach ($list as [$text, $encoded]) {
                if ($encoded) {
                    if ($charset === null && preg_match("/^([^']*)'[^']*'(.*)$/s", $text, $c) === 1) {
                        [$charset, $text] = [$c[1], $c[2]];
                    }
                    $text = rawurldecode($text);
                }
                $bytes .= $text;
            }
            $out[$name] = self::utf8($bytes, $charset); // trae los nombres con tildes completos: manda sobre `filename`
        }

        return [$main, $out];
    }

    /** Unos bytes en UTF-8, según la codificación que dicen tener. */
    public static function utf8(string $bytes, ?string $charset): string
    {
        $name = strtolower(trim((string) $charset, " \t\"'"));
        $name = self::ALIASES[$name] ?? $name;
        $valid = mb_check_encoding($bytes, 'UTF-8');
        if (in_array($name, self::PLAIN, true)) {
            return $valid ? $bytes : (self::nearlyUtf8($bytes) ? mb_scrub($bytes, 'UTF-8') : self::latin($bytes));
        }
        if ($name === 'windows-1252') {
            // «Dice» latin1 y trae UTF-8: en un texto de verdad en latin1, dos letras raras seguidas que además formen UTF-8 no se dan.
            return $valid ? $bytes : self::latin($bytes);
        }
        try {
            return mb_scrub((string) mb_convert_encoding($bytes, 'UTF-8', $name), 'UTF-8');
        } catch (ValueError) {
            $text = @iconv($name, 'UTF-8//IGNORE', $bytes);

            return $text !== false && ($text !== '' || $bytes === '') ? mb_scrub($text, 'UTF-8') : ($valid ? $bytes : self::latin($bytes));
        }
    }

    /** Una seguidilla de palabras codificadas. */
    private static function words(string $run): string
    {
        preg_match_all('/=\?([^?\s*]+)(?:\*[^?\s]*)?\?([bq])\?([^?]*)\?=/i', $run, $m, PREG_SET_ORDER);
        $out = '';
        $bytes = '';
        $charset = null;
        foreach ($m as [, $name, $how, $data]) {
            $name = strtolower($name);
            if ($charset !== null && $name !== $charset) {
                $out .= self::utf8($bytes, $charset);
                $bytes = '';
            }
            $charset = $name;
            $bytes .= strtolower($how) === 'b' ? (string) base64_decode($data) : quoted_printable_decode(str_replace('_', ' ', $data));
        }

        return $out.self::utf8($bytes, $charset);
    }

    private static function latin(string $bytes): string
    {
        return (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    /** ¿Es UTF-8 con algún daño (un texto cortado a la mitad de una letra) y no otra codificación? */
    private static function nearlyUtf8(string $bytes): bool
    {
        $bad = substr_count(mb_scrub($bytes, 'UTF-8'), '?') - substr_count($bytes, '?');
        $good = preg_match_all('/[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}/', $bytes);

        return $good > 0 && $good >= $bad;
    }
}
