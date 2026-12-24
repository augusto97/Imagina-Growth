<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

/**
 * ¿Este texto puede decir algo? (0.93.0). Un saludo, un «ok», un emoji, un número suelto o un enlace no se le preguntan a la IA: nada de eso
 * cuesta. Ante la duda sí se pregunta.
 */
final class Worth
{
    /** Cortesía: un mensaje hecho solo de estas palabras no dice nada. */
    private const SMALL_TALK = ['hola', 'holaa', 'holaaa', 'holis', 'ola', 'alo', 'hey', 'hi', 'hello', 'saludos', 'saludo', 'cordial', 'buenas', 'buenos', 'buena', 'buen', 'bueno', 'bien', 'dia', 'dias',
        'tarde', 'tardes', 'noche', 'noches', 'que', 'tal', 'mas', 'como', 'esta', 'estas', 'estan', 'le', 'va', 'todo', 'gracias', 'graciass', 'muchas', 'muchisimas', 'mil', 'muy', 'amable', 'amables',
        'ok', 'okay', 'okey', 'oki', 'okis', 'vale', 'listo', 'lista', 'dale', 'de', 'una', 'perfecto', 'perfecta', 'genial', 'excelente', 'super', 'claro', 'si', 'sii', 'siii', 'sip', 'ya', 'ah', 'aja',
        'aa', 'ahh', 'eh', 'mm', 'mmm', 'jaja', 'jajaja', 'jajajaja', 'jeje', 'entiendo', 'entendido', 'quedo', 'atento', 'atenta', 'pendiente', 'espero', 'por', 'favor', 'porfa', 'porfavor', 'con',
        'gusto', 'igualmente', 'feliz', 'lindo', 'linda', 'bendiciones', 'chao', 'chau', 'adios', 'hasta', 'luego', 'pronto', 'nos', 'vemos', 'senor', 'senora', 'senorita', 'amigo', 'amiga', 'a', 'usted',
        'ustedes', 'tu', 'y', 'e', 'disculpa', 'disculpe', 'hay', 'alguien', 'ahi', 'cordialmente', 'ayuda'];

    public static function says(string $text): bool
    {
        // Sin enlaces, correos ni números: «2» contesta un menú y un enlace no es una idea.
        $fold = Phrase::fold((string) preg_replace(['#https?://\S+#iu', '/\S+@\S+/u'], ' ', $text));
        $words = array_values(array_filter(explode(' ', $fold), fn (string $w): bool => preg_match('/[a-z]/', $w) === 1));
        if ($words === [] || $words === ['no']) {
            return false;
        }
        $left = array_diff($words, self::SMALL_TALK);
        // «No» suma algo si va con más («no está bien»); «no, gracias» no.
        if ($left === ['no'] || array_values($left) === ['no']) {
            return array_diff($words, ['no', 'gracias', 'muchas', 'mil', 'senor', 'senora', 'por', 'ahora', 'muy', 'amable']) !== [];
        }

        return $left !== [];
    }
}
