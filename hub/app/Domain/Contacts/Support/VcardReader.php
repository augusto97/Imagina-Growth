<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

/**
 * Contactos del celular (.vcf, vCard 2.1, 3.0 y 4.0) como filas de la importación (0.33.0, revisión de módulos K15).
 *
 * Android exporta 2.1 con `QUOTED-PRINTABLE` y saltos suaves; el iPhone y Google, 3.0 con líneas dobladas y grupos
 * (`item1.TEL`). De cada tarjeta sale un teléfono (el preferido, si no el celular, si no el primero), un correo, el
 * nombre y el apellido, la ciudad, el cumpleaños (solo con año) y la empresa. Una tarjeta sin teléfono ni correo no
 * se puede importar: se cuenta en `dropped` y no va en las filas.
 */
final class VcardReader
{
    public const MAX_CARDS = 100_000;

    /** Encabezados en el idioma de `CsvReader::suggest`, así el mapeo sale solo. */
    public const HEADERS = ['Nombre', 'Apellido', 'Teléfono', 'Correo', 'Ciudad', 'Cumpleaños', 'Empresa'];

    public static function looksLikeVcard(string $head): bool
    {
        $head = (string) preg_replace('/^\xEF\xBB\xBF/', '', $head);

        return preg_match('/^\s*BEGIN:VCARD/i', $head) === 1;
    }

    /** @return array{rows: list<list<string>>, dropped: int, truncated: bool} */
    public static function read(string $content): array
    {
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $rows = [];
        $dropped = 0;
        $truncated = false;
        $card = null;
        foreach (self::logicalLines($content) as $line) {
            [$name, $params, $value] = self::property($line);
            if ($name === 'BEGIN' && strtoupper(trim($value)) === 'VCARD') {
                $card = [];

                continue;
            }
            if ($name === 'END' && strtoupper(trim($value)) === 'VCARD') {
                if ($card !== null) {
                    $row = self::row($card);
                    if ($row === null) {
                        $dropped++;
                    } elseif (count($rows) < self::MAX_CARDS) {
                        $rows[] = $row;
                    } else {
                        $truncated = true;
                    }
                }
                $card = null;

                continue;
            }
            if ($card !== null && $name !== '') {
                $card[$name][] = ['params' => $params, 'value' => self::decode($params, $value)];
            }
        }

        return ['rows' => $rows, 'dropped' => $dropped, 'truncated' => $truncated];
    }

    /** Une las líneas dobladas (un espacio o tab al inicio) y los saltos suaves de QUOTED-PRINTABLE («=» al final). */
    private static function logicalLines(string $content): \Generator
    {
        $current = null;
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $raw) {
            if ($current !== null && ($raw !== '' && ($raw[0] === ' ' || $raw[0] === "\t"))) {
                $current .= substr($raw, 1);

                continue;
            }
            if ($current !== null && str_ends_with($current, '=') && stripos($current, 'QUOTED-PRINTABLE') !== false && self::beforeValue($current)) {
                $current = substr($current, 0, -1).$raw;

                continue;
            }
            if ($current !== null) {
                yield $current;
            }
            $current = $raw;
        }
        if ($current !== null) {
            yield $current;
        }
    }

    /** El «QUOTED-PRINTABLE» de la línea está en los parámetros (antes de los dos puntos), no en el valor. */
    private static function beforeValue(string $line): bool
    {
        $colon = strpos($line, ':');

        return $colon !== false && stripos(substr($line, 0, $colon), 'QUOTED-PRINTABLE') !== false;
    }

    /** @return array{string, array<string, list<string>>, string} nombre sin grupo, parámetros y valor */
    private static function property(string $line): array
    {
        $colon = strpos($line, ':');
        if ($colon === false) {
            return ['', [], ''];
        }
        $parts = explode(';', substr($line, 0, $colon));
        $name = strtoupper((string) array_shift($parts));
        if (str_contains($name, '.')) {
            $name = substr($name, (int) strrpos($name, '.') + 1);
        }
        $params = [];
        foreach ($parts as $part) {
            if (str_contains($part, '=')) {
                [$key, $val] = explode('=', $part, 2);
                foreach (explode(',', trim($val, '"')) as $v) {
                    $params[strtoupper(trim($key))][] = strtoupper(trim($v));
                }
            } else {
                // vCard 2.1: los tipos van sueltos («TEL;CELL;PREF:…»).
                $params['TYPE'][] = strtoupper(trim($part));
            }
        }

        return [$name, $params, substr($line, $colon + 1)];
    }

    /** @param  array<string, list<string>>  $params */
    private static function decode(array $params, string $value): string
    {
        $encoding = $params['ENCODING'][0] ?? '';
        if ($encoding === 'B' || $encoding === 'BASE64') {
            return '';
        }
        if ($encoding === 'QUOTED-PRINTABLE') {
            $value = quoted_printable_decode($value);
        }
        $charset = $params['CHARSET'][0] ?? 'UTF-8';
        if ($charset !== 'UTF-8' && in_array($charset, array_map('strtoupper', mb_list_encodings()), true)) {
            // Un texto que no se puede convertir queda vacío, no con letras rotas.
            $value = mb_convert_encoding($value, 'UTF-8', $charset) ?: '';
        }

        return mb_check_encoding($value, 'UTF-8') ? $value : (mb_convert_encoding($value, 'UTF-8', 'Windows-1252') ?: '');
    }

    /**
     * @param  array<string, list<array{params: array<string, list<string>>, value: string}>>  $card
     * @return list<string>|null
     */
    private static function row(array $card): ?array
    {
        $phone = self::pick($card['TEL'] ?? [], ['CELL', 'MOBILE']);
        $phone = $phone !== null ? trim((string) preg_replace('/^tel:/i', '', $phone)) : '';
        $email = trim((string) (self::pick($card['EMAIL'] ?? [], []) ?? ''));
        if ($phone === '' && $email === '') {
            return null;
        }
        $n = self::components($card['N'][0]['value'] ?? '');
        $first = trim(implode(' ', array_filter([$n[1] ?? '', $n[2] ?? ''])));
        $last = trim($n[0] ?? '');
        if ($first === '' && $last === '') {
            $first = self::text($card['FN'][0]['value'] ?? '');
        }
        $adr = self::components($card['ADR'][0]['value'] ?? '');

        return array_map(fn (string $v) => mb_substr(trim($v), 0, XlsxReader::MAX_CELL), [
            $first,
            $last,
            $phone,
            $email,
            $adr[3] ?? '',
            self::birthday($card['BDAY'][0]['value'] ?? ''),
            self::components($card['ORG'][0]['value'] ?? '')[0] ?? '',
        ]);
    }

    /**
     * El valor preferido (`PREF` o `TYPE=pref`), si no el del primer tipo pedido, si no el primero.
     *
     * @param  list<array{params: array<string, list<string>>, value: string}>  $values
     * @param  list<string>  $types
     */
    private static function pick(array $values, array $types): ?string
    {
        $values = array_values(array_filter($values, fn ($v) => trim($v['value']) !== ''));
        if ($values === []) {
            return null;
        }
        foreach ($values as $v) {
            if (in_array('PREF', $v['params']['TYPE'] ?? [], true) || isset($v['params']['PREF'])) {
                return $v['value'];
            }
        }
        foreach ($values as $v) {
            if (array_intersect($types, $v['params']['TYPE'] ?? []) !== []) {
                return $v['value'];
            }
        }

        return $values[0]['value'];
    }

    /** @return list<string> las partes de un valor compuesto (N, ADR, ORG), separadas por «;» sin escapar */
    private static function components(string $value): array
    {
        $parts = preg_split('/(?<!\\\\);/', $value) ?: [];

        return array_map(fn (string $p) => self::text($p), $parts);
    }

    private static function text(string $value): string
    {
        return trim(strtr($value, ['\\n' => ' ', '\\N' => ' ', '\\,' => ',', '\\;' => ';', '\\\\' => '\\']));
    }

    /** `YYYY-MM-DD`, `YYYYMMDD` o con hora; sin año («--0315», o el 1604 con que el iPhone marca «sin año») no sirve. */
    private static function birthday(string $value): string
    {
        if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', trim($value), $m) !== 1 || (int) $m[1] < 1900 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return '';
        }

        return "{$m[1]}-{$m[2]}-{$m[3]}";
    }
}
