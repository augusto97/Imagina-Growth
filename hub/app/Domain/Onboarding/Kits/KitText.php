<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

use App\Domain\Knowledge\Support\KnowledgeText;

/**
 * Los textos de un oficio (0.89.0): **la** forma de llenar sus espacios y de saber si el negocio ya tiene algo con ese nombre.
 *
 * Un espacio es `[clave]`, con la clave declarada en `blanks`. Con el dato escrito queda el dato; sin él, `[Cómo se llama]`,
 * que el estudio marca como «por completar» y el agente nunca le manda a un cliente (`UnfilledBlanks`). Lo que solo sirve con
 * el dato (una pregunta frecuente, una respuesta rápida) ni siquiera se crea: espera a que lo escriban.
 */
final class KitText
{
    public const BLANK = '/\[([a-z][a-z0-9_]{1,39})\]/';

    /** @return list<string> las claves de los espacios de un texto, sin repetir */
    public static function blanksIn(string ...$texts): array
    {
        preg_match_all(self::BLANK, implode("\n", $texts), $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * Los datos que todavía le faltan a un texto.
     *
     * @param  array<string, string>  $values
     * @return list<string>
     */
    public static function missing(array $values, ?string ...$texts): array
    {
        return array_values(array_filter(self::blanksIn(...array_map(strval(...), $texts)), fn (string $key): bool => trim($values[$key] ?? '') === ''));
    }

    /**
     * El texto con sus datos. El dato entra en medio de una frase: en una línea y sin el punto final, que ya pone el texto. Si la
     * empieza, va con mayúscula. El panel hace lo mismo para mostrarlo mientras se escribe (`segments` en `logic.ts`).
     *
     * @param  array<string, string>  $values
     * @param  array<string, string>  $labels  cómo se llama cada dato (`Kit::labelsOfBlanks`)
     */
    public static function fill(string $text, array $values, array $labels): string
    {
        return (string) preg_replace_callback(self::BLANK, function (array $m) use ($text, $values, $labels): string {
            [[, $at], [$key]] = $m;
            $value = self::inline($values[$key] ?? '');
            if ($value === '') {
                return '['.($labels[$key] ?? $key).']';
            }

            return preg_match('/(^|[.!?])\s*$/D', substr($text, 0, $at)) === 1 ? self::capital($value) : $value;
        }, $text, flags: PREG_OFFSET_CAPTURE);
    }

    public static function capital(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /** Los pasos de una situación como los lee una persona: sin el nombre de las herramientas («Busca horarios con …»). */
    public static function forPerson(string $steps): string
    {
        return (string) preg_replace('/ con [a-z]+(?:_[a-z]+)+\b/u', '', $steps);
    }

    /** ¿Está ese bloque en el texto, en sus propios renglones? */
    public static function hasBlock(string $text, string $block): bool
    {
        return $block !== '' && str_contains("\n{$text}\n", "\n{$block}\n");
    }

    private static function inline(string $value): string
    {
        $lines = array_values(array_filter(array_map(fn (string $line): string => trim($line, " \t.;,"), preg_split('/\R/u', $value) ?: []), fn (string $line): bool => $line !== ''));

        return implode('; ', $lines);
    }

    /** El nombre sin tildes, mayúsculas, signos ni plural: así se reconoce lo que el negocio ya tiene. */
    public static function name(string $text): string
    {
        $normal = KnowledgeText::normalize($text);

        return $normal !== '' ? $normal : mb_strtolower(trim($text));
    }

    /** La huella de algo que creó un oficio: si cambia, alguien lo tocó. */
    public static function hash(mixed $content): string
    {
        return sha1((string) json_encode($content, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }
}
