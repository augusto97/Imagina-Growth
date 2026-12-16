<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * **La** conversión de valores entre Growth y una celda de Base (0.64.0).
 *
 * Del lado de Growth cada dato tiene la forma de su clase (`GrowthFields::KINDS`): texto, número, fecha `Y-m-d`, fecha y
 * hora, sí/no, la palabra de una opción (`select`), una lista de palabras (`multi`) o IDs de registros (`relation`).
 * `toBase` la vuelve la celda del tipo de campo de Base; `fromBase` hace lo contrario; `canonical` la deja comparable
 * (la huella de `BaseRecord::field_hashes`).
 */
final class ValueCodec
{
    public const TEXT_MAX = 5000;

    /** La forma comparable de un valor de Growth: vacío, nulo y lista vacía son lo mismo. */
    public static function canonical(string $kind, mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return $kind === 'bool' ? '0' : '';
        }

        return match ($kind) {
            'number', 'money' => is_numeric($value) ? number_format(round((float) $value, 2), 2, '.', '') : '',
            'bool' => self::truthy($value) === true ? '1' : '0',
            'date' => (string) self::date($value, 'UTC'),
            'datetime' => ($at = self::moment($value, 'UTC')) !== null ? $at->utc()->format('Y-m-d H:i') : '',
            'select' => mb_strtolower(self::text($value)),
            'multi' => implode("\n", self::sortedWords(is_array($value) ? $value : explode(',', self::text($value)))),
            'relation' => implode(',', self::sortedIds(is_array($value) ? $value : [$value])),
            'email' => mb_strtolower(self::text($value)),
            default => self::text($value),
        };
    }

    public static function hash(string $kind, mixed $value): string
    {
        return substr(sha1($kind.'|'.self::canonical($kind, $value)), 0, 16);
    }

    /**
     * Un valor de Growth como celda de Base. `$option` da el `value` de una opción por su palabra (y la crea si falta) o
     * null si no se puede. `$timezone` es la del negocio (las fechas sin hora).
     *
     * @param  array<string, mixed>  $meta  `{type, options}` del campo de Base
     * @param  callable(string): ?string|null  $option
     */
    public static function toBase(string $kind, array $meta, mixed $value, ?callable $option, string $timezone): mixed
    {
        $type = (string) ($meta['type'] ?? 'text');
        $empty = $value === null || $value === '' || $value === [];

        return match ($type) {
            'checkbox' => ! $empty && self::truthy($value) === true,
            'number' => $empty || ! is_numeric($value) ? null : (float) $value,
            'currency' => $empty || ! is_numeric($value) ? null : round((float) $value, 2),
            'date' => $empty ? null : self::date($value, $timezone),
            'datetime' => $empty || ($at = self::moment($value, $timezone)) === null ? null : $at->utc()->format('Y-m-d\TH:i:s\Z'),
            'email' => $empty ? null : self::email(self::text($value)),
            'phone' => $empty ? null : self::phone(self::text($value)),
            'url' => $empty || preg_match('#\Ahttps?://#i', self::text($value)) !== 1 ? null : self::text($value),
            'relation' => self::sortedIds(is_array($value) ? $value : ($empty ? [] : [$value])),
            'select' => $empty || $option === null ? null : $option(self::words($kind, $value)[0] ?? ''),
            'multi_select' => $option === null ? [] : array_values(array_filter(array_map(fn (string $w) => $option($w), self::words($kind, $value)), fn ($v) => $v !== null && $v !== '')),
            default => $empty ? null : mb_substr(self::asText($kind, $value, $timezone), 0, self::TEXT_MAX),
        };
    }

    /**
     * Una celda de Base como valor de Growth de esa clase.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function fromBase(string $kind, array $meta, mixed $cell, string $timezone): mixed
    {
        $type = (string) ($meta['type'] ?? 'text');
        if ($type === 'select' || $type === 'multi_select') {
            $values = is_array($cell) ? $cell : ($cell === null || $cell === '' ? [] : [$cell]);
            $cell = array_map(fn ($v) => self::optionLabel($meta, (string) $v), array_values(array_filter($values, 'is_scalar')));
            if ($type === 'select') {
                $cell = $cell[0] ?? null;
            }
        }
        if ($cell === null || $cell === '' || $cell === []) {
            return $kind === 'multi' ? [] : ($kind === 'bool' ? false : null);
        }

        return match ($kind) {
            'number', 'money' => is_numeric($cell) ? (float) $cell : (is_string($cell) && is_numeric(str_replace(',', '.', trim($cell))) ? (float) str_replace(',', '.', trim($cell)) : null),
            'bool' => self::truthy($cell) === true,
            'date' => self::date($cell, $timezone),
            'datetime' => self::moment($cell, $timezone),
            'multi' => self::cleanWords(is_array($cell) ? $cell : explode(',', self::text($cell))),
            'relation' => self::sortedIds(is_array($cell) ? $cell : [$cell]),
            default => is_array($cell) ? implode(', ', array_map(fn ($v) => self::text($v), $cell)) : mb_substr(self::text($cell), 0, self::TEXT_MAX),
        };
    }

    /**
     * La palabra de una opción de un campo de selección de Base (o el valor tal cual).
     *
     * @param  array<string, mixed>  $meta
     */
    public static function optionLabel(array $meta, string $value): string
    {
        foreach ((array) ($meta['options'] ?? []) as $option) {
            if (is_array($option) && (string) ($option['value'] ?? '') === $value) {
                $label = trim((string) ($option['label'] ?? ''));

                return $label !== '' ? $label : $value;
            }
        }

        return $value;
    }

    /**
     * El `value` de la opción que corresponde a una palabra (por palabra o por valor, sin mayúsculas ni tildes).
     *
     * @param  array<string, mixed>  $meta
     */
    public static function optionValue(array $meta, string $word): ?string
    {
        $wanted = GrowthFields::slug($word);
        if ($wanted === '') {
            return null;
        }
        foreach ((array) ($meta['options'] ?? []) as $option) {
            if (! is_array($option)) {
                continue;
            }
            $value = (string) ($option['value'] ?? '');
            if ($value !== '' && (GrowthFields::slug((string) ($option['label'] ?? '')) === $wanted || GrowthFields::slug($value) === $wanted)) {
                return $value;
            }
        }

        return null;
    }

    public static function truthy(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        $text = GrowthFields::slug(self::text($value));

        return match (true) {
            in_array($text, ['1', 'si', 'yes', 'true', 'x', 'verdadero', 'ok'], true) => true,
            in_array($text, ['0', 'no', 'false', 'falso', ''], true) => false,
            default => null,
        };
    }

    public static function date(mixed $value, string $timezone): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->copy()->setTimezone($timezone)->format('Y-m-d');
        }
        $text = self::text($value);
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $text, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $text : null;
        }
        $at = self::moment($text, $timezone);

        return $at?->setTimezone($timezone)->format('Y-m-d');
    }

    public static function moment(mixed $value, string $timezone): ?CarbonImmutable
    {
        if ($value instanceof CarbonInterface) {
            return CarbonImmutable::instance($value);
        }
        $text = self::text($value);
        if ($text === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($text, $timezone);
        } catch (Throwable) {
            return null;
        }
    }

    private static function email(string $text): ?string
    {
        $text = mb_strtolower(trim($text));

        return filter_var($text, FILTER_VALIDATE_EMAIL) !== false ? $text : null;
    }

    private static function phone(string $text): ?string
    {
        $digits = (string) preg_replace('/[^\d+]/', '', $text);

        return preg_match('/\A\+\d{7,15}\z/', $digits) === 1 ? $digits : null;
    }

    private static function asText(string $kind, mixed $value, string $timezone): string
    {
        return match ($kind) {
            'bool' => self::truthy($value) === true ? (string) __('imagina_base.yes') : (string) __('imagina_base.no'),
            'number' => is_numeric($value) ? rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') : self::text($value),
            'money' => is_numeric($value) ? number_format((float) $value, 2, '.', '') : self::text($value),
            'date' => (string) self::date($value, $timezone),
            'datetime' => ($at = self::moment($value, $timezone)) !== null ? $at->setTimezone($timezone)->format('Y-m-d H:i') : '',
            'multi', 'relation' => implode(', ', array_map(fn ($v) => self::text($v), is_array($value) ? $value : [$value])),
            default => self::text($value),
        };
    }

    /** @return list<string> */
    private static function words(string $kind, mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (is_array($value)) {
            return self::cleanWords($value);
        }

        return self::cleanWords([$kind === 'bool' ? self::asText('bool', $value, 'UTC') : self::text($value)]);
    }

    /**
     * @param  array<mixed>  $words
     * @return list<string>
     */
    private static function cleanWords(array $words): array
    {
        $out = [];
        foreach ($words as $word) {
            $word = trim(mb_substr(self::text($word), 0, 190));
            if ($word !== '' && ! in_array(mb_strtolower($word), array_map('mb_strtolower', $out), true)) {
                $out[] = $word;
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $words
     * @return list<string>
     */
    private static function sortedWords(array $words): array
    {
        $out = array_map('mb_strtolower', self::cleanWords($words));
        sort($out);

        return $out;
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<int>
     */
    private static function sortedIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (is_array($id)) {
                $id = $id['id'] ?? null;
            }
            if (is_numeric($id) && (int) $id > 0) {
                $out[(int) $id] = (int) $id;
            }
        }
        sort($out);

        return $out;
    }

    private static function text(mixed $value): string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) ? trim((string) preg_replace('/[^\S\n]+/u', ' ', str_replace("\r", '', (string) $value))) : '';
    }
}
