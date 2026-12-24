<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Support\ExactFigures;
use App\Domain\Knowledge\Support\KnowledgeText;

/**
 * Lo que respondió el equipo en los chats en los que el agente no supo (0.89.0, docs/diseno/se-mantiene-solo.md §6): se le propone al dueño **tal
 * cual lo escribieron**, y solo si todos dijeron lo mismo. Si dijeron cosas distintas se muestran, sin elegir por él. La IA no redacta nada aquí.
 */
final class FrictionReplies
{
    public const MAX_CHARS = 400;

    /** Cuántas respuestas distintas se muestran. */
    public const MAX_SHOWN = 3;

    private const GREETING = '/^(?:hola+|buen(?:a|o)s\s+(?:d[ií]as|tardes|noches)|buen\s+d[ií]a|buenas|qu[eé]\s+tal|saludos|hey|c[oó]mo\s+est[aá]s?|con\s+(?:mucho\s+)?gusto|un\s+gusto|disculpa(?:s|\s+la\s+demora)?|\[nombre\])(?![\p{L}\p{N}])[\s,.;:!¡¿?)\p{So}\x{FE0F}\x{1F3FB}-\x{1F3FF}]*/iu';

    /** «Déjame reviso», «ya te confirmo»: el equipo todavía no respondió. */
    private const HOLD = '/\b(?:d[eé]j(?:a|e)(?:me|nos)|perm[ií]t(?:e|a)(?:me|nos)|(?:un|dame\s+un|en\s+un)\s+(?:moment\w*|segund\w*|minut\w*|instante)|(?:voy|vamos)\s+a\s+(?:revisar|confirmar|consultar|averiguar|verificar|preguntar)'
        .'|(?:ya|ahora|ahorita|enseguida)\s+(?:te|le|les|lo)\s+\p{L}+|lo\s+(?:reviso|consulto|averiguo|verifico|confirmo))(?![\p{L}\p{N}])/iu';

    /** «Te cuento que…» responde si sigue algo; solo, no. */
    private const TELL = '/\b(?:te|le|les)\s+(?:confirm|averigu|cuent|avis|escrib|inform)\w*(?:\s+que)?/iu';

    /** Habla del pedido o la cita de esa persona: no le sirve a otra. */
    private const PERSONAL = '/\b(?:tu|su|el)\s+(?:pedido|orden|cita|paquete|gu[ií]a|compra|factura)\b/iu';

    /** Lo que cuenta de un plazo: 3 días no son 3 horas. */
    private const UNITS = ['minuto', 'hora', 'dia', 'semana', 'mes', 'ano'];

    /** Sin el saludo ni el nombre; vacío si no queda algo que sirva para otra persona. */
    public static function clean(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        for ($i = 0; $i < 4 && preg_match(self::GREETING, $text) === 1; $i++) {
            $text = trim((string) preg_replace(self::GREETING, '', $text, 1));
        }
        // Lo que habla de esa persona (su nombre, su teléfono) no se le dice a otra.
        if ($text === '' || preg_match('/\[(?:nombre|correo|teléfono)\]/u', $text) === 1 || mb_strlen($text) > self::MAX_CHARS) {
            return '';
        }

        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /**
     * De varios mensajes seguidos del equipo, los que responden: sin saludos, sin las preguntas que hizo y sin «ya te confirmo».
     *
     * @param  list<string>  $messages
     */
    public static function answerIn(array $messages): string
    {
        $kept = [];
        foreach ($messages as $message) {
            $text = self::clean($message);
            if ($text !== '' && ! str_ends_with(rtrim($text), '?') && ! self::waits($text)) {
                $kept[] = $text;
            }
        }

        return self::clean(implode(' ', array_map(fn (string $t): string => preg_match('/[.!?…)]$/u', $t) === 1 ? $t : $t.'.', $kept === [] ? [] : array_slice($kept, 0, 3))));
    }

    /** «Ya te confirmo» no responde nada; «ya te confirmo: son 3 días», sí. */
    private static function waits(string $text): bool
    {
        if (preg_match('/\d/u', $text) === 1) {
            return false;
        }

        return preg_match(self::HOLD, $text) === 1 || (preg_match(self::TELL, $text) === 1 && count(FrictionWords::stems((string) preg_replace(self::TELL, ' ', $text))) < 2);
    }

    /** Sin que la IA lo diga: le sirve a cualquiera que pregunte lo mismo si trae una cifra, un sí o un no, o habla de eso, y no del pedido de esa persona. */
    public static function answers(string $reply, string $about): bool
    {
        return $reply !== '' && preg_match(self::PERSONAL, $reply) !== 1
            && (preg_match('/\d/u', $reply) === 1 || self::yesNo($reply) !== null || array_intersect(FrictionWords::stems($reply), FrictionWords::stems($about)) !== []);
    }

    /**
     * Las respuestas distintas, primero la que más se dio, con cuántas veces.
     *
     * @param  list<string>  $texts
     * @return list<array{text: string, times: int}>
     */
    public static function groups(array $texts): array
    {
        $groups = [];
        foreach ($texts as $text) {
            foreach ($groups as $i => $group) {
                if (self::same($group['text'], $text)) {
                    // Se queda la más completa: dicen lo mismo.
                    $groups[$i] = ['text' => mb_strlen($text) > mb_strlen($group['text']) ? $text : $group['text'], 'times' => $group['times'] + 1];

                    continue 2;
                }
            }
            $groups[] = ['text' => $text, 'times' => 1];
        }
        usort($groups, fn (array $a, array $b): int => $b['times'] <=> $a['times']);

        return $groups;
    }

    /** Dicen lo mismo: las mismas cifras en las mismas unidades, el mismo sí o no y, si no traen cifras, casi las mismas palabras. */
    public static function same(string $a, string $b): bool
    {
        if (KnowledgeText::normalize($a) === KnowledgeText::normalize($b)) {
            return true;
        }
        $figures = self::figures($a);
        if ($figures !== self::figures($b) || self::units($a) !== self::units($b)) {
            return false;
        }
        [$yes, $no] = [self::yesNo($a), self::yesNo($b)];
        if ($yes !== null && $no !== null && $yes !== $no) {
            return false;
        }
        [$x, $y] = array_map(fn (string $t): array => array_values(array_filter(FrictionWords::stems($t), fn (string $s): bool => ! ctype_digit($s))), [$a, $b]);
        if ($x === [] || $y === []) {
            return $figures !== [] || $yes === $no;
        }
        $shared = count(array_intersect($x, $y));

        // Con las mismas cifras basta con que hablen de lo mismo; sin cifras, un «sí» con otras palabras no basta si nombra otra cosa.
        return $figures !== [] ? $shared >= 1 || self::units($a) !== [] : $shared / min(count($x), count($y)) >= 0.6;
    }

    /** @return list<string> las cifras del texto, en orden, con su porcentaje */
    private static function figures(string $text): array
    {
        $out = array_map(fn (array $f): string => rtrim(rtrim(number_format($f['values'][0], 2, '.', ''), '0'), '.').($f['percent'] ? '%' : ''), ExactFigures::figures($text));
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /** @return list<string> */
    private static function units(string $text): array
    {
        $words = explode(' ', KnowledgeText::normalize($text));

        return array_values(array_intersect(self::UNITS, $words));
    }

    /** ¿Dice que sí o que no? Null si no es una respuesta de sí o no. */
    private static function yesNo(string $text): ?bool
    {
        $text = ' '.trim((string) preg_replace('/[^\p{L}\s]+/u', ' ', mb_strtolower($text))).' ';

        return match (true) {
            preg_match('/^\s*(?:\p{L}+\s+){0,2}(?:no|tampoco|ya no)\s/u', $text) === 1 => false,
            preg_match('/^\s*(?:s[ií]|claro|por supuesto|correcto)\s/u', $text) === 1 => true,
            default => null,
        };
    }
}
