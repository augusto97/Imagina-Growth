<?php

declare(strict_types=1);

namespace App\Domain\Boards\Support;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * La regla de las columnas de un tablero (0.43.0): nombres libres en el orden que se mandan, sin repetir el nombre, con
 * un color de la lista y una clave que no cambia aunque se renombre (así las personas no se mueven al cambiar el nombre).
 * Una columna nueva recibe su clave aquí; una que ya existía conserva la suya.
 */
final class BoardColumns
{
    public const MAX = 20;

    public const LABEL_MAX = 40;

    public const COLORS = ['gray', 'blue', 'green', 'yellow', 'orange', 'red', 'purple', 'pink'];

    public const KEY_PATTERN = '/^[a-z0-9]{6,16}$/';

    /**
     * @param  list<array<string, mixed>>  $input  `[{key?, label, color?}]` en el orden del tablero
     * @param  list<string>  $existing  claves que ya tiene el tablero
     * @return list<array{key: string, label: string, color: string}>
     */
    public static function normalize(array $input, array $existing = []): array
    {
        if ($input === []) {
            throw ValidationException::withMessages(['columns' => __('El tablero necesita al menos una columna.')]);
        }
        if (count($input) > self::MAX) {
            throw ValidationException::withMessages(['columns' => __('Un tablero tiene hasta :max columnas.', ['max' => self::MAX])]);
        }
        $out = [];
        $labels = [];
        $used = [];
        foreach (array_values($input) as $i => $column) {
            $label = trim(preg_replace('/\s+/u', ' ', (string) ($column['label'] ?? '')) ?? '');
            if ($label === '') {
                throw ValidationException::withMessages(["columns.{$i}.label" => __('Ponle nombre a la columna.')]);
            }
            if (mb_strlen($label) > self::LABEL_MAX) {
                throw ValidationException::withMessages(["columns.{$i}.label" => __('El nombre de la columna tiene hasta :max letras.', ['max' => self::LABEL_MAX])]);
            }
            $folded = mb_strtolower(Str::ascii($label));
            if (in_array($folded, $labels, true)) {
                throw ValidationException::withMessages(["columns.{$i}.label" => __('Ya hay una columna «:name».', ['name' => $label])]);
            }
            $labels[] = $folded;
            $key = is_string($column['key'] ?? null) ? $column['key'] : '';
            // Solo se respeta la clave de una columna que ya existía; cualquier otra recibe una nueva.
            if (! in_array($key, $existing, true) || in_array($key, $used, true)) {
                $key = self::newKey(array_merge($existing, $used));
            }
            $used[] = $key;
            $color = is_string($column['color'] ?? null) && in_array($column['color'], self::COLORS, true) ? $column['color'] : 'gray';
            $out[] = ['key' => $key, 'label' => $label, 'color' => $color];
        }

        return $out;
    }

    /** @param list<string> $taken */
    public static function newKey(array $taken): string
    {
        do {
            $key = Str::lower(Str::random(8));
        } while (! preg_match(self::KEY_PATTERN, $key) || in_array($key, $taken, true));

        return $key;
    }
}
