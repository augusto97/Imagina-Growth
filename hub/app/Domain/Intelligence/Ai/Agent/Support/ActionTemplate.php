<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Support\Net\UnsafeUrl;

/**
 * **La** sustitución de `{{…}}` de las acciones propias (0.22.0, docs/diseno/acciones-revisor.md §3.1), sin Liquid:
 *
 * - En la URL, cada valor va con `rawurlencode` (nunca rompe la ruta ni la consulta). Un valor que es solo `.` o `..`
 *   (0.67.0, seguridad E10) cambiaría la ruta (`/pedidos/{{id}}` → `/pedidos/..`): no se arma la URL (`UnsafeUrl`).
 * - En el cuerpo (JSON), cada valor va como valor JSON del tipo del campo: `{{cantidad}}` o `"{{cantidad}}"` → `3`,
 *   `{{guia}}` → `"ABC-123"`; dentro de un texto (`"Hola {{contacto.nombre}}"`) va escapado como parte del texto. Nunca
 *   se concatena sin escapar.
 * - En los textos (`confirm_template`, `done_template`), tal cual.
 *
 * Las variables son los campos de la acción, `contacto.nombre`, `contacto.telefono`, `contacto.correo`, `conversacion.id`, `conversacion.enlace`
 * (el chat en el panel, para dejárselo al equipo), `fecha.hoy` (la del negocio, `2026-12-24`; las dos, 0.90.0) y, en `done_template`,
 * `respuesta.<etiqueta>`.
 */
final class ActionTemplate
{
    /** Las variables del contacto y la conversación que ofrece el editor (además de los campos). */
    public const CONTEXT_VARIABLES = ['contacto.nombre', 'contacto.telefono', 'contacto.correo', 'conversacion.id', 'conversacion.enlace', 'fecha.hoy'];

    private const PATTERN = '/\{\{\s*([^{}\s][^{}]*?)\s*\}\}/u';

    /** @return list<string> los nombres que usa el texto, sin repetir */
    public static function placeholders(string $text): array
    {
        if (preg_match_all(self::PATTERN, $text, $m) === 0) {
            return [];
        }

        return array_values(array_unique(array_map('strval', $m[1])));
    }

    /**
     * @param  array<string, mixed>  $vars
     *
     * @throws UnsafeUrl si un valor es un segmento de punto (`.` o `..`)
     */
    public static function url(string $url, array $vars): string
    {
        if (self::dotSegment($url, $vars) !== null) {
            throw new UnsafeUrl('invalid_url');
        }

        return (string) preg_replace_callback(self::PATTERN, fn (array $m) => rawurlencode(self::scalar($vars[$m[1]] ?? '')), $url);
    }

    /**
     * La variable de la URL cuyo valor es solo `.` o `..` (un segmento de punto que sube o se queda en la ruta), o null.
     * `rawurlencode` no cambia los puntos y el servidor (o curl) resuelve esos segmentos.
     *
     * @param  array<string, mixed>  $vars
     */
    public static function dotSegment(string $url, array $vars): ?string
    {
        foreach (self::placeholders($url) as $name) {
            if (in_array(trim(self::scalar($vars[$name] ?? '')), ['.', '..'], true)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * El cuerpo con los valores como JSON de su tipo.
     *
     * @param  array<string, mixed>  $vars
     */
    public static function body(string $body, array $vars): string
    {
        // 1) "{{x}}" entre comillas, solo: el valor JSON tipado (con sus comillas si es texto).
        $out = (string) preg_replace_callback('/"\s*\{\{\s*([^{}\s][^{}]*?)\s*\}\}\s*"/u', fn (array $m) => self::json($vars[$m[1]] ?? null), $body);
        // 2) Dentro de un texto JSON: escapado como parte del texto. 3) Suelto: el valor JSON.
        $parts = preg_split('/("(?:[^"\\\\]|\\\\.)*")/u', $out, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$out];
        foreach ($parts as $i => $part) {
            $inString = $i % 2 === 1;
            $parts[$i] = (string) preg_replace_callback(self::PATTERN, function (array $m) use ($vars, $inString): string {
                $value = $vars[$m[1]] ?? null;

                return $inString ? substr(self::json(self::scalar($value)), 1, -1) : self::json($value);
            }, $part);
        }

        return implode('', $parts);
    }

    /** @param  array<string, mixed>  $vars */
    public static function text(string $template, array $vars): string
    {
        return trim((string) preg_replace_callback(self::PATTERN, fn (array $m) => self::scalar($vars[$m[1]] ?? ''), $template));
    }

    /**
     * Lo que el negocio escribió para cuando queda hecho, con lo que contestó el sistema (`{{respuesta.etiqueta}}`); '' si no escribió nada.
     *
     * @param  array<string, mixed>  $vars
     * @param  array<string, mixed>  $values
     */
    public static function done(?string $template, array $vars, array $values): string
    {
        $answer = [];
        foreach ($values as $label => $value) {
            $answer['respuesta.'.$label] = $value;
        }

        return $template === null || trim($template) === '' ? '' : self::text($template, $vars + $answer);
    }

    /**
     * Lo que contestó el sistema, un dato por línea: «Reserva: R-15».
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    public static function listed(array $values): array
    {
        $out = [];
        foreach ($values as $label => $value) {
            $out[] = mb_ucfirst(str_replace('_', ' ', (string) $label)).': '.self::scalar($value);
        }

        return $out;
    }

    /** ¿El host de la URL lleva variables? (no se permite: la llamada siempre va al mismo servidor) */
    public static function hostHasPlaceholder(string $url): bool
    {
        $rest = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim($url)) ?? '';
        $parts = preg_split('#[/?\#]#', $rest, 2);
        $host = is_array($parts) ? (string) ($parts[0] ?? '') : $rest;

        return str_contains($host, '{{') || str_contains($host, '}}');
    }

    /** El valor como texto (para la URL y los mensajes). */
    public static function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
