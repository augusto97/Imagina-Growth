<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Knowledge\Support\KnowledgeText;

/**
 * ¿Preguntan lo mismo? Para juntar por palabras los chats en los que el agente se quedó sin respuesta (0.89.0, docs/diseno/se-mantiene-solo.md
 * §6): sin IA y, con ella, para lo que ya tiene su pregunta. Prefiere dejar algo suelto antes que mezclar dos asuntos: «¿cuánto vale el envío?»
 * y «¿cuánto se demora el envío?» comparten palabras y no son lo mismo.
 */
final class FrictionWords
{
    /** Distintas palabras para lo mismo (las primeras 5 letras, como las deja `stems`). Las que empiezan por «$» dicen qué se quiere saber. */
    private const SYNONYMS = [
        'costo' => '$precio', 'costa' => '$precio', 'cuest' => '$precio', 'preci' => '$precio', 'valor' => '$precio', 'val' => '$precio', 'valen' => '$precio', 'tarif' => '$precio', 'cobra' => '$precio',
        'tiemp' => '$tiempo', 'demor' => '$tiempo', 'tarda' => '$tiempo', 'plazo' => '$tiempo',
        'horar' => '$horario', 'abren' => '$horario', 'abier' => '$horario', 'cierr' => '$horario', 'atien' => '$horario',
        'pago' => '$pago', 'pagar' => '$pago', 'pagan' => '$pago', 'grati' => '$gratis', 'descu' => '$descuento', 'promo' => '$descuento', 'factu' => '$factura',
        'cambi' => '$cambio', 'devol' => '$cambio', 'garan' => '$garantia', 'ubica' => '$lugar', 'direc' => '$lugar',
        'envio' => 'envio', 'envia' => 'envio', 'entre' => 'envio', 'domic' => 'envio', 'despa' => 'envio',
    ];

    /** Palabras que dicen cómo se preguntó y no qué: salen en los resúmenes de la IA y en casi cualquier chat. */
    private const FILLER = ['clien', 'pregu', 'quier', 'sab', 'sabe', 'conoc', 'vario', 'digo', 'decir', 'dice', 'dan', 'da', 'das', 'dar', 'respo', 'confi', 'podri', 'gusta', 'perso', 'busca', 'neces', 'solic', 'pide',
        'ficha', 'equip', 'negoc', 'dato', 'infor', 'tema', 'ayuda', 'duda', 'favor', 'porfi', 'segun', 'ahora', 'acerc', 'respe', 'algun', 'otro', 'otra', 'gener', 'mas'];

    /**
     * Las palabras que cuentan, sin repetir, en su orden.
     *
     * @return list<string>
     */
    public static function stems(string $text): array
    {
        $out = [];
        foreach (KnowledgeText::terms($text) as $term) {
            $stem = mb_substr((string) $term, 0, 5);
            if (! in_array($stem, self::FILLER, true)) {
                $out[self::SYNONYMS[$stem] ?? $stem] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    /** Lo mismo dicho de otra forma: las mismas palabras, o las mismas y algún detalle («a Cali») que no cambia qué se quiere saber. */
    public static function same(string $a, string $b): bool
    {
        return self::match(self::stems($a), self::stems($b));
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    public static function match(array $a, array $b): bool
    {
        if ($a === [] || $b === []) {
            return false;
        }
        $shared = count(array_intersect($a, $b));
        [$small, $big] = [min(count($a), count($b)), max(count($a), count($b))];
        if ($shared === $big) {
            return true;
        }
        if (self::aspects($a) !== self::aspects($b)) {
            return false;
        }

        // Todas las de la más corta y como mucho dos detalles, o casi todas en dos preguntas largas.
        return ($shared === $small && $small >= 2 && $big - $small <= 2) || ($shared >= 3 && $shared / $big >= 0.8);
    }

    /**
     * Las formas de decir un asunto, en palabras que se comparan.
     *
     * @return list<list<string>>
     */
    public static function forms(string ...$texts): array
    {
        return array_values(array_map(self::stems(...), array_filter($texts, self::comparable(...))));
    }

    /**
     * El asunto que dice lo mismo; si hay varios, el que más se parece.
     *
     * @param  list<string>  $texts
     * @param  array<string, list<list<string>>>  $themes  las formas de decir cada uno (`forms`)
     */
    public static function closest(array $texts, array $themes): ?string
    {
        $best = null;
        $score = 0.0;
        foreach ($texts as $text) {
            $stems = self::stems($text);
            foreach ($themes as $id => $forms) {
                foreach ($forms as $form) {
                    $alike = count(array_intersect($stems, $form)) / max(count($stems), count($form), 1);
                    if ($alike > $score && self::match($stems, $form)) {
                        [$best, $score] = [(string) $id, $alike];
                    }
                }
            }
        }

        return $best;
    }

    /** Una frase de varias preguntas o un desahogo no se compara por palabras. */
    public static function comparable(string $text): bool
    {
        $count = count(self::stems($text));

        return $count >= 1 && $count <= 6;
    }

    /**
     * @param  list<string>  $stems
     * @return list<string> qué se quiere saber: el precio, el tiempo…
     */
    private static function aspects(array $stems): array
    {
        $aspects = array_values(array_filter($stems, fn (string $s): bool => str_starts_with($s, '$')));
        sort($aspects);

        return $aspects;
    }
}
