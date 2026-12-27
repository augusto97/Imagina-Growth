<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

/**
 * Lo que una pantalla cambió de los ajustes del agente, parte por parte (0.77.0, inteligencia.md §6.14).
 *
 * El estudio manda solo lo que la persona cambió (`{handoff_rules: {on_sale: false}}`) y, en `base`, cómo estaba eso
 * cuando lo cargó. Con eso el servidor sabe dos cosas: qué tocar (lo demás queda como esté en el borrador) y si alguien
 * más cambió **lo mismo** entre tanto (`conflicts()`), para preguntar en lugar de pisarlo en silencio. Dos pestañas que
 * cambian partes distintas se suman.
 */
final class AgentDraftPatch
{
    /** Los grupos que se comparan y se guardan clave por clave; lo demás va completo (una lista, un texto, el descuento). */
    private const BY_KEY = ['personality', 'attention', 'handoff_rules', 'skills', 'follow_up', 'learning', 'review', 'organize', 'charges', 'mail'];

    /** Lo que siempre mandaban las pantallas de antes de la 0.77.0: el formulario completo. */
    private const WHOLE_FORM = ['enabled', 'default_mode', 'max_steps', 'personality', 'attention', 'handoff_rules', 'skills', 'follow_up', 'learning', 'discount_rules'];

    /**
     * Una pantalla abierta desde antes de la 0.77.0 cargaba lo publicado y devolvía el formulario completo: de ahí solo
     * cuenta lo que cambió frente a lo publicado; el resto es lo que ella no tocó, y no puede borrar el borrador.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $published  lo publicado como lo ve la pantalla (`AgentSettingsController::present`)
     * @return array<string, mixed>
     */
    public static function fromWholeForm(array $data, array $published): array
    {
        if (array_key_exists('base', $data) || array_diff(self::WHOLE_FORM, array_keys($data)) !== []) {
            return $data;
        }
        foreach (self::paths($data) as [$field, $key]) {
            if (! array_key_exists($field, $published)) {
                continue;
            }
            if ($key === null) {
                if (self::same($data[$field], $published[$field])) {
                    unset($data[$field]);
                }
            } elseif (self::same($data[$field][$key], $published[$field][$key] ?? null)) {
                unset($data[$field][$key]);
                if ($data[$field] === []) {
                    unset($data[$field]);
                }
            }
        }

        return $data;
    }

    /**
     * Los campos que otra pestaña u otra persona cambió después de abrir la pantalla, y que esta también quiere cambiar.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $current  el borrador de ahora como lo ve la pantalla
     * @param  list<string>  $byKey  los grupos que van clave por clave
     * @return list<string> `handoff_rules.on_sale`, `instruction_sections`…
     */
    public static function conflicts(array $data, array $current, array $byKey = self::BY_KEY): array
    {
        $base = (array) ($data['base'] ?? []);
        $out = [];
        foreach (self::paths($data, $byKey) as [$field, $key]) {
            $from = $key === null ? $base : (array) ($base[$field] ?? []);
            $name = $key ?? $field;
            if (! array_key_exists($name, $from)) {
                continue;
            }
            $now = $key === null ? ($current[$field] ?? null) : ($current[$field][$key] ?? null);
            $wanted = $key === null ? $data[$field] : $data[$field][$key];
            if (! self::same($now, $from[$name]) && ! self::same($now, $wanted)) {
                $out[] = $key === null ? $field : "{$field}.{$key}";
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $byKey
     * @return list<array{0: string, 1: string|null}>
     */
    private static function paths(array $data, array $byKey = self::BY_KEY): array
    {
        $out = [];
        foreach (array_diff_key($data, array_flip(['draft', 'base', 'overwrite'])) as $field => $value) {
            if (! in_array($field, $byKey, true) || ! is_array($value)) {
                $out[] = [$field, null];

                continue;
            }
            foreach (array_keys($value) as $key) {
                $out[] = [$field, (string) $key];
            }
        }

        return $out;
    }

    /** ¿Dicen lo mismo? Vacío es vacío (null, texto en blanco), un número es el mismo venga como texto o no, y el orden de las claves no cuenta. */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::plain($a) === self::plain($b);
    }

    private static function plain(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_map(self::plain(...), $value);
            if (! array_is_list($value)) {
                ksort($value);
            }

            return $value;
        }
        if (is_string($value)) {
            $value = trim($value);
        }

        return $value === '' || $value === null ? null : (is_numeric($value) ? (float) $value : $value);
    }
}
