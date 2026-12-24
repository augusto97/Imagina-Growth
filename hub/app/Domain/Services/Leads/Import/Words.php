<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use Normalizer;

/** Un texto de otro programa para compararlo: sin tildes, mayúsculas, signos ni espacios de más. */
final class Words
{
    public static function key(string $text): string
    {
        $plain = (string) preg_replace('/\p{Mn}/u', '', Normalizer::normalize($text, Normalizer::FORM_D) ?: $text);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($plain)));
    }

    /** Lo mismo escrito distinto («Cotizado», « COTIZADO ») es un solo valor; si solo trae signos o emojis, cuenta como viene. */
    public static function group(string $text): string
    {
        return self::key($text) ?: mb_strtolower(trim($text));
    }

    /** ¿Los dos nombres pueden ser de la misma persona? «Ana Ruiz» y «ANA MARÍA RUIZ» sí; «Ana Ruiz» y «Pedro Ruiz» no. */
    public static function sameName(string $one, string $other): bool
    {
        $a = explode(' ', self::key($one));
        $b = explode(' ', self::key($other));
        if ($a === [''] || $b === ['']) {
            return true; // sin nombre no hay con qué dudar
        }
        $common = count(array_intersect($a, $b));

        return $common >= min(2, count($a), count($b));
    }
}
